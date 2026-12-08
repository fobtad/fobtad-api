<?php

namespace Tests\Feature;

use App\Models\Hospital;
use App\Models\HospitalUser;
use App\Models\OrgWallet;
use App\Models\OrgWalletTransaction;
use App\Services\OrgWalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class HospitalWalletTest extends TestCase
{
    use RefreshDatabase;

    private Hospital $hospital;
    private HospitalUser $admin;
    private array $verify = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.paystack.secret_key' => 'sk_test_fake']);
        $this->hospital = Hospital::create(['name' => 'Reddington Hospital', 'email' => 'h@t.test', 'phone' => '0800', 'address' => 'Lagos', 'status' => 'active']);
        $this->admin = $this->staff('admin');

        Http::fake([
            'api.paystack.co/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.test/x']]),
            'api.paystack.co/transaction/verify/*' => fn() => Http::response(['status' => true, 'data' => $this->verify]),
            'api.paystack.co/customer' => Http::response(['status' => true, 'data' => ['customer_code' => 'CUS_hosp']]),
            'api.paystack.co/dedicated_account' => Http::response(['status' => true, 'data' => [
                'id' => 9, 'account_number' => '9930000777', 'account_name' => 'FOBTAD/REDDINGTON HOSPITAL', 'bank' => ['name' => 'Test Bank', 'slug' => 'test-bank'],
            ]]),
        ]);
    }

    private function staff(string $role): HospitalUser
    {
        return HospitalUser::create(['hospital_id' => $this->hospital->id, 'first_name' => 'S', 'last_name' => $role, 'email' => "$role@t.test", 'password' => Hash::make('secret123'), 'role' => $role, 'is_active' => true]);
    }

    private function webhook(array $data)
    {
        $body = json_encode(['event' => 'charge.success', 'data' => $data]);
        return $this->call('POST', '/api/v1/wallet/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_PAYSTACK_SIGNATURE' => hash_hmac('sha512', $body, 'sk_test_fake'),
        ], $body);
    }

    public function test_card_top_up_credits_the_hospital_wallet_once(): void
    {
        Sanctum::actingAs($this->admin);
        $ref = $this->postJson('/api/v1/hospital/wallet/fund', ['amount' => 25000, 'return_url' => 'https://hospital.fobtad.com/wallet'])
            ->assertOk()->json('data.reference');
        Http::assertSent(fn($r) => str_ends_with($r->url(), '/initialize') && $r['callback_url'] === 'https://hospital.fobtad.com/wallet' && $r['amount'] === 2500000);

        $this->verify = ['reference' => $ref, 'status' => 'success', 'currency' => 'NGN', 'amount' => 2500000, 'channel' => 'card', 'domain' => 'test'];
        $this->getJson("/api/v1/hospital/wallet/verify/{$ref}")->assertOk()->assertJsonPath('data.balance', 25000);
        $this->webhook($this->verify)->assertOk();

        $this->getJson('/api/v1/hospital/wallet')->assertJsonPath('data.balance', 25000)->assertJsonCount(1, 'data.transactions');
    }

    public function test_a_short_payment_is_not_credited(): void
    {
        Sanctum::actingAs($this->admin);
        $ref = $this->postJson('/api/v1/hospital/wallet/fund', ['amount' => 25000])->json('data.reference');

        $this->verify = ['reference' => $ref, 'status' => 'success', 'currency' => 'NGN', 'amount' => 100000];
        $this->getJson("/api/v1/hospital/wallet/verify/{$ref}")->assertStatus(422);
        $this->assertEquals(0, OrgWallet::first()->balance);
    }

    public function test_return_url_must_be_ours(): void
    {
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/v1/hospital/wallet/fund', ['amount' => 5000, 'return_url' => 'https://evil.example/wallet'])->assertOk();
        Http::assertSent(fn($r) => str_ends_with($r->url(), '/initialize') && str_ends_with($r['callback_url'], '/api/v1/payments/callback'));
    }

    public function test_staff_can_view_but_not_top_up(): void
    {
        Sanctum::actingAs($this->staff('staff'));
        $this->getJson('/api/v1/hospital/wallet')->assertOk()->assertJsonPath('data.can_fund', false);
        $this->postJson('/api/v1/hospital/wallet/fund', ['amount' => 5000])->assertForbidden();
        $this->postJson('/api/v1/hospital/wallet/virtual-account')->assertForbidden();
    }

    public function test_bank_transfer_to_the_hospital_account_number(): void
    {
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/v1/hospital/wallet/virtual-account')->assertCreated()->assertJsonPath('data.account_number', '9930000777');
        $this->postJson('/api/v1/hospital/wallet/virtual-account')->assertCreated();
        Http::assertSent(fn($r) => str_ends_with($r->url(), '/customer') && $r['first_name'] === 'Reddington' && $r['last_name'] === 'Hospital');

        $this->verify = [
            'reference' => 'TRF1', 'status' => 'success', 'currency' => 'NGN', 'amount' => 15000000, 'channel' => 'dedicated_nuban', 'domain' => 'test',
            'customer' => ['customer_code' => 'CUS_hosp'],
            'authorization' => ['channel' => 'dedicated_nuban', 'receiver_bank_account_number' => '9930000777', 'sender_name' => 'REDDINGTON'],
        ];
        $this->webhook($this->verify)->assertOk();
        $this->webhook($this->verify)->assertOk();

        $this->assertEquals(150000, OrgWallet::first()->balance);
        $this->assertEquals(1, OrgWalletTransaction::where('source', 'bank_transfer')->count());
        $this->getJson('/api/v1/hospital/wallet')->assertJsonPath('data.virtual_account.account_number', '9930000777')
            ->assertJsonMissingPath('data.virtual_account.customer_code');
    }

    public function test_debit_takes_money_once_and_never_below_zero(): void
    {
        $service = app(OrgWalletService::class);
        $wallet = $service->walletFor($this->hospital);
        $wallet->update(['balance' => 10000]);

        $service->debit($wallet, 6000, 'SVC-1', 'Ambulance request');
        $service->debit($wallet, 6000, 'SVC-1', 'Ambulance request');
        $this->assertEquals(4000, $wallet->fresh()->balance);

        $this->expectException(\DomainException::class);
        $service->debit($wallet, 6000, 'SVC-2', 'Ambulance request');
    }
}
