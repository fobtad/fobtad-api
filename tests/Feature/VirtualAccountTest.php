<?php

namespace Tests\Feature;

use App\Models\Patient;
use App\Models\VirtualAccount;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class VirtualAccountTest extends TestCase
{
    use RefreshDatabase;

    private Patient $patient;
    private array $verify = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.paystack.secret_key' => 'sk_test_fake']);
        $this->patient = Patient::create(['first_name' => 'Ada', 'last_name' => 'Obi', 'email' => 'ada@t.test', 'phone' => '08000000000', 'password' => Hash::make('x')]);

        Http::fake([
            'api.paystack.co/customer' => Http::response(['status' => true, 'data' => ['customer_code' => 'CUS_ada']]),
            'api.paystack.co/dedicated_account' => Http::response(['status' => true, 'data' => [
                'id' => 77, 'account_number' => '9930000001', 'account_name' => 'FOBTAD/ADA OBI', 'bank' => ['name' => 'Test Bank', 'slug' => 'test-bank'],
            ]]),
            'api.paystack.co/transaction/verify/*' => fn() => Http::response(['status' => true, 'data' => $this->verify]),
        ]);
    }

    private function transfer(string $reference, int $kobo, string $account = '9930000001'): array
    {
        return [
            'reference' => $reference, 'status' => 'success', 'currency' => 'NGN', 'amount' => $kobo, 'channel' => 'dedicated_nuban', 'domain' => 'test',
            'customer' => ['customer_code' => 'CUS_ada'],
            'authorization' => ['channel' => 'dedicated_nuban', 'receiver_bank_account_number' => $account, 'sender_name' => 'ADA OBI'],
        ];
    }

    private function webhook(array $data)
    {
        $body = json_encode(['event' => 'charge.success', 'data' => $data]);
        return $this->call('POST', '/api/v1/wallet/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_PAYSTACK_SIGNATURE' => hash_hmac('sha512', $body, 'sk_test_fake'),
        ], $body);
    }

    public function test_a_patient_gets_one_real_account_number(): void
    {
        Sanctum::actingAs($this->patient);

        $this->postJson('/api/v1/wallet/virtual-account')->assertCreated()->assertJsonPath('data.account_number', '9930000001');
        $this->postJson('/api/v1/wallet/virtual-account')->assertCreated();

        $this->assertEquals(1, VirtualAccount::count());
        $this->getJson('/api/v1/wallet')->assertJsonPath('data.virtual_accounts.0.bank_name', 'Test Bank');
        Http::assertSent(fn($r) => str_ends_with($r->url(), '/dedicated_account') && $r['preferred_bank'] === 'test-bank');
    }

    public function test_a_transfer_credits_the_wallet_once(): void
    {
        Sanctum::actingAs($this->patient);
        $this->postJson('/api/v1/wallet/virtual-account')->assertCreated();

        $this->verify = $this->transfer('T123', 500000);
        $this->webhook($this->verify)->assertOk();
        $this->webhook($this->verify)->assertOk();

        $wallet = Wallet::where('patient_id', $this->patient->id)->first();
        $this->assertEquals(5000, $wallet->balance);
        $this->assertEquals(1, WalletTransaction::where('reference', 'T123')->where('source', 'bank_transfer')->count());
    }

    public function test_the_webhook_amount_is_not_trusted(): void
    {
        Sanctum::actingAs($this->patient);
        $this->postJson('/api/v1/wallet/virtual-account')->assertCreated();

        // Paystack says ₦50 even though the webhook claims ₦5,000.
        $this->verify = $this->transfer('T9', 5000);
        $this->webhook($this->transfer('T9', 500000))->assertOk();

        $this->assertEquals(50, Wallet::where('patient_id', $this->patient->id)->first()->balance);
    }

    public function test_a_transfer_to_an_unknown_account_credits_nobody(): void
    {
        $this->verify = $this->transfer('T5', 100000, '1111111111');
        $this->verify['customer']['customer_code'] = 'CUS_other';
        $this->webhook($this->verify)->assertOk();

        $this->assertEquals(0, WalletTransaction::count());
    }
}
