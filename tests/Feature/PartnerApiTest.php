<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Ambulance;
use App\Models\Booking;
use App\Models\Earning;
use App\Models\Hospital;
use App\Models\HospitalUser;
use App\Models\OrgWallet;
use App\Models\Paramedic;
use App\Models\PartnerApiKey;
use App\Models\PlatformSetting;
use App\Services\OrgWalletService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PartnerApiTest extends TestCase
{
    use RefreshDatabase;

    private Hospital $requester;
    private Hospital $partner;
    private HospitalUser $requesterAdmin;
    private HospitalUser $partnerStaff;
    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        $this->requester = Hospital::create(['name' => 'Clinic A', 'email' => 'a@t.test', 'phone' => '1', 'address' => 'Ikeja', 'status' => 'active', 'latitude' => 6.60, 'longitude' => 3.35]);
        $this->partner = Hospital::create(['name' => 'Hospital B', 'email' => 'b@t.test', 'phone' => '2', 'address' => 'VI', 'status' => 'active', 'latitude' => 6.43, 'longitude' => 3.42]);
        $this->requesterAdmin = $this->user($this->requester, 'admin', 'ra');
        $this->partnerStaff = $this->user($this->partner, 'admin', 'pb');

        Sanctum::actingAs($this->requesterAdmin);
        $this->key = $this->postJson('/api/v1/hospital/api-keys', ['name' => 'HMS'])->assertCreated()->json('data.key');
        $this->app['auth']->forgetGuards();
    }

    private function user(Hospital $h, string $role, string $tag): HospitalUser
    {
        return HospitalUser::create(['hospital_id' => $h->id, 'first_name' => 'U', 'last_name' => $tag, 'email' => "$tag@t.test", 'password' => Hash::make('secret123'), 'role' => $role, 'is_active' => true]);
    }

    private function api(string $method, string $uri, array $body = [])
    {
        return $this->withHeader('Authorization', "Bearer {$this->key}")->json($method, "/api/v1/partner{$uri}", $body);
    }

    private function fund(float $amount, float $credit = 0): OrgWallet
    {
        $wallet = app(OrgWalletService::class)->walletFor($this->requester);
        $wallet->update(['balance' => $amount, 'credit_limit' => $credit]);
        return $wallet;
    }

    private function request(array $over = [])
    {
        return $this->api('POST', '/requests', array_replace_recursive([
            'external_reference' => 'HMS-1',
            'type' => 'emergency',
            'patient' => ['name' => 'Tunde Bello', 'phone' => '0803 123 4567', 'age' => 54],
            'pickup' => ['address' => '12 Allen Ave, Ikeja', 'latitude' => 6.60, 'longitude' => 3.35],
            'incident_type' => 'Chest pain',
        ], $over));
    }

    public function test_keys_are_required_and_revocable(): void
    {
        $this->getJson('/api/v1/partner/wallet')->assertUnauthorized();
        $this->withHeader('Authorization', 'Bearer fbk_test_nope')->getJson('/api/v1/partner/wallet')->assertUnauthorized();
        $this->api('GET', '/wallet')->assertOk();

        $this->assertEquals(64, strlen(PartnerApiKey::first()->key_hash));
        $this->assertStringNotContainsString($this->key, json_encode(PartnerApiKey::first()->toArray()));

        Sanctum::actingAs($this->requesterAdmin);
        $this->deleteJson('/api/v1/hospital/api-keys/' . PartnerApiKey::first()->id)->assertOk();
        $this->app['auth']->forgetGuards();
        $this->api('GET', '/wallet')->assertUnauthorized();
    }

    public function test_only_admins_create_keys(): void
    {
        Sanctum::actingAs($this->user($this->requester, 'staff', 'st'));
        $this->postJson('/api/v1/hospital/api-keys', ['name' => 'x'])->assertForbidden();
    }

    public function test_request_reserves_the_fare_and_completion_charges_it(): void
    {
        $wallet = $this->fund(1000000);

        $res = $this->request()->assertCreated()
            ->assertJsonPath('data.assigned_hospital.name', 'Hospital B')
            ->assertJsonPath('data.status', 'pending');
        $fare = $res->json('data.fare');
        $this->assertGreaterThan(0, $fare);
        $this->assertEquals([1000000, $fare], [$wallet->fresh()->balance, $wallet->fresh()->held]);

        // Same external_reference = same booking, no second reserve.
        $this->request()->assertOk();
        $this->assertEquals(1, Booking::where('source', 'api')->count());

        // Hospital B accepts and completes the trip in its portal.
        $booking = Booking::where('source', 'api')->first();
        $medic = Paramedic::create(['hospital_id' => $this->partner->id, 'first_name' => 'M', 'last_name' => 'O', 'email' => 'm@t.test', 'phone' => '0809', 'status' => 'available']);
        $amb = Ambulance::create(['hospital_id' => $this->partner->id, 'plate_number' => 'LAG-1', 'type' => 'standard', 'status' => 'available']);
        Sanctum::actingAs($this->partnerStaff);
        $this->putJson("/api/v1/hospital/bookings/{$booking->id}/accept", ['paramedic_id' => $medic->id, 'ambulance_id' => $amb->id])->assertOk();
        $this->putJson("/api/v1/hospital/bookings/{$booking->id}/complete", ['pickup_wait_minutes' => 50])->assertOk();
        $this->app['auth']->forgetGuards();

        // The hospital is charged the fare plus 30 min of waiting beyond the free 20 (1 hour BLS, + 10%).
        $wallet->refresh();
        $this->assertEquals([1000000 - $fare - 16500, 0], [$wallet->balance, $wallet->held]);
        $this->api('GET', '/requests/HMS-1')->assertJsonPath('data.waiting.charge', 16500)->assertJsonPath('data.fare', $fare + 16500);
        $this->api('GET', '/requests/HMS-1')->assertOk()->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.payment_status', 'paid')->assertJsonPath('data.crew.ambulance.plate_number', 'LAG-1');
        $this->assertEquals($this->partner->id, Earning::first()->payee_id);
    }

    public function test_non_emergency_needs_money_but_emergency_can_use_credit(): void
    {
        $this->fund(0, 500000);

        $this->request(['type' => 'scheduled', 'external_reference' => 'S1', 'scheduled_at' => now()->addDay()->toIso8601String()])
            ->assertStatus(402);
        $this->request()->assertCreated();

        $this->fund(0, 0);
        $this->request(['external_reference' => 'E2'])->assertStatus(402);
        $this->assertEquals(1, Booking::where('source', 'api')->count());
    }

    public function test_cancel_before_crew_releases_the_reserve(): void
    {
        $wallet = $this->fund(1000000);
        $this->request()->assertCreated();

        $this->api('POST', '/requests/HMS-1/cancel', ['reason' => 'Patient stabilised'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertEquals([1000000, 0], [$wallet->fresh()->balance, $wallet->fresh()->held]);
        $this->api('POST', '/requests/HMS-1/cancel')->assertStatus(409);
    }

    public function test_cancel_after_crew_assigned_charges_the_partner_fee(): void
    {
        PlatformSetting::put('partner_cancellation_fee', 5000);
        $wallet = $this->fund(1000000);
        $this->request()->assertCreated();
        Booking::where('source', 'api')->first()->update(['status' => 'accepted', 'accepted_at' => now()]);

        $this->api('POST', '/requests/HMS-1/cancel')->assertOk();
        $this->assertEquals([995000, 0], [$wallet->fresh()->balance, $wallet->fresh()->held]);
    }

    public function test_declining_hospital_hands_it_back_to_fobtad(): void
    {
        $this->fund(1000000);
        $this->request()->assertCreated();
        $booking = Booking::where('source', 'api')->first();

        Sanctum::actingAs($this->partnerStaff);
        $this->putJson("/api/v1/hospital/bookings/{$booking->id}/decline")->assertOk();
        $this->app['auth']->forgetGuards();

        $this->assertEquals(['pending', null], [$booking->fresh()->status, $booking->fresh()->hospital_id]);
        $this->api('GET', '/requests/HMS-1')->assertJsonPath('data.status', 'awaiting_dispatch');
    }

    public function test_hospitals_only_see_their_own_requests(): void
    {
        $this->fund(1000000);
        $this->request()->assertCreated();

        PartnerApiKey::query()->delete();
        [, $other] = PartnerApiKey::issue($this->partner, 'x', 'y');
        $this->withHeader('Authorization', "Bearer {$other}")->getJson('/api/v1/partner/requests/HMS-1')->assertNotFound();
    }

    public function test_quote_uses_the_hospital_rate_card(): void
    {
        PlatformSetting::put('partner_rates', ['emergency' => ['base' => 1000, 'per_km' => 0, 'floor' => 20000]] + PlatformSetting::DEFAULTS['partner_rates']);
        $this->api('POST', '/quote', ['type' => 'emergency', 'pickup_latitude' => 6.6, 'pickup_longitude' => 3.35])
            ->assertOk()->assertJsonPath('data.fare', 22000); // ₦20,000 to the team + 10% on top
    }

    public function test_portal_lists_requests_sent(): void
    {
        $this->fund(1000000);
        $this->request()->assertCreated();
        Sanctum::actingAs($this->requesterAdmin);
        $this->getJson('/api/v1/hospital/partner-requests')->assertOk()->assertJsonPath('data.items.0.patient', 'Tunde Bello');
        $this->assertEquals(1000000 - Booking::first()->fare, $this->getJson('/api/v1/hospital/wallet')->json('data.available'));
    }

    public function test_admin_reopen_reserves_again_and_refund_goes_to_the_hospital_wallet(): void
    {
        $wallet = $this->fund(1000000);
        $this->request()->assertCreated();
        $this->api('POST', '/requests/HMS-1/cancel')->assertOk();
        $booking = Booking::where('source', 'api')->first();
        $fare = $booking->fare;

        Sanctum::actingAs(Admin::create(['first_name' => 'A', 'last_name' => 'S', 'email' => 's@fobtad.test', 'password' => Hash::make('secret12345'), 'role' => 'super_admin']));
        $this->putJson("/api/v1/admin/bookings/{$booking->id}/reassign", ['hospital_id' => $this->partner->id])->assertOk();
        $this->assertEquals($fare, $wallet->fresh()->held);

        $booking->fresh()->update(['status' => 'completed', 'completed_at' => now()]);
        $this->assertEquals([1000000 - $fare, 0], [$wallet->fresh()->balance, $wallet->fresh()->held]);

        $this->postJson("/api/v1/admin/bookings/{$booking->id}/refund", ['amount' => 1000, 'reason' => 'Late arrival'])->assertOk();
        $this->assertEquals(1000000 - $fare + 1000, $wallet->fresh()->balance);

        $this->putJson("/api/v1/admin/hospitals/{$this->requester->id}/wallet", ['credit_limit' => 200000])->assertOk();
        $this->assertEquals(200000, $wallet->fresh()->credit_limit);
    }

    public function test_admin_finance_tracks_hospital_wallets(): void
    {
        $wallet = $this->fund(1000000);
        $wallet->transactions()->create(['type' => 'credit', 'amount' => 1000000, 'reference' => 'OWL-T1', 'description' => 'Wallet top-up by card', 'source' => 'card', 'status' => 'success']);
        $wallet->transactions()->create(['type' => 'credit', 'amount' => 5000, 'reference' => 'OWL-T2', 'description' => 'Abandoned', 'source' => 'card', 'status' => 'pending']);
        $this->request()->assertCreated();
        $booking = Booking::where('source', 'api')->first();
        $booking->update(['status' => 'completed', 'completed_at' => now()]);

        Sanctum::actingAs(Admin::create(['first_name' => 'A', 'last_name' => 'F', 'email' => 'f@fobtad.test', 'password' => Hash::make('secret12345'), 'role' => 'support']));

        $rows = collect($this->getJson('/api/v1/admin/finance/hospital-wallets')->assertOk()->json('data.data'));
        $this->assertEquals(1000000 - $booking->fare, $rows->firstWhere('name', 'Clinic A')['balance']);
        $this->assertEquals(0, $rows->firstWhere('name', 'Hospital B')['balance']);

        $tx = $this->getJson('/api/v1/admin/finance/hospital-wallet-transactions')->assertOk()->json('data.data');
        $this->assertEquals(['Clinic A', 'Clinic A'], array_column($tx, 'hospital_name'));
        $this->assertEquals(['service_charge', 'card'], array_column($tx, 'source'));

        $sum = $this->getJson('/api/v1/admin/finance/summary')->assertOk()->json('data');
        $this->assertEquals([1000000, $booking->fare], [$sum['hospital_topups'], $sum['hospital_charges']]);

        $this->assertEquals(1, $this->getJson('/api/v1/admin/bookings?requester_hospital_id='.$booking->requester_hospital_id)->assertOk()->json('data.total'));
        $this->assertEquals(0, $this->getJson('/api/v1/admin/bookings?requester_hospital_id='.$booking->hospital_id)->json('data.total'));
        $this->assertEquals(0, $this->getJson('/api/v1/admin/payouts?payee_type=hospital&payee_id='.$booking->hospital_id)->assertOk()->json('data.total'));

        $wallet->update(['balance' => -2000]);
        $this->assertEquals(1, $this->getJson('/api/v1/admin/finance/hospital-wallets?filter=owing')->json('data.total'));
        $this->assertEquals(2000, $this->getJson('/api/v1/admin/finance/summary')->json('data.hospital_owing'));
    }

    public function test_hospitals_pay_the_rate_card_plus_ten_percent(): void
    {
        $this->api('POST', '/quote', ['type' => 'emergency'])->assertOk()->assertJsonPath('data.fare', 165000);
        $this->api('POST', '/quote', ['type' => 'emergency', 'ambulance_type' => 'advanced'])->assertOk()->assertJsonPath('data.fare', 220000);
    }
}
