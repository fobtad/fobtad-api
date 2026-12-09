<?php

namespace Tests\Feature;

use App\Models\Ambulance;
use App\Models\Booking;
use App\Models\Earning;
use App\Models\Hospital;
use App\Models\Notification;
use App\Models\OrgWallet;
use App\Models\OrgWalletHold;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ClearTestBookingsTest extends TestCase
{
    use RefreshDatabase;

    private Patient $patient;
    private Hospital $hospital;
    private Booking $done;
    private Booking $apiOpen;
    private OrgWallet $orgWallet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->hospital = Hospital::create(['name' => 'H', 'email' => 'h@t.test', 'phone' => '1', 'address' => 'Lagos', 'status' => 'active']);
        $requester = Hospital::create(['name' => 'R', 'email' => 'r@t.test', 'phone' => '2', 'address' => 'Lagos', 'status' => 'active']);
        $this->patient = Patient::create(['first_name' => 'P', 'last_name' => 'A', 'email' => 'p@t.test', 'phone' => '01', 'password' => Hash::make('x')]);
        Wallet::create(['patient_id' => $this->patient->id, 'balance' => 5100, 'currency' => 'NGN', 'status' => 'active']);

        $base = ['patient_id' => $this->patient->id, 'hospital_id' => $this->hospital->id, 'type' => 'emergency', 'pickup_address' => 'VI', 'fare' => 10000];
        $this->done = Booking::create($base + ['status' => 'completed']);
        Payment::create(['booking_id' => $this->done->id, 'patient_id' => $this->patient->id, 'reference' => 'PAY-1', 'amount' => 10000, 'method' => 'card', 'status' => 'success', 'paystack_response' => ['domain' => 'test']]);
        Earning::create(['booking_id' => $this->done->id, 'payee_type' => 'hospital', 'payee_id' => $this->hospital->id, 'gross' => 10000, 'commission_percent' => 10, 'commission' => 1000, 'net' => 9000]);

        $this->orgWallet = OrgWallet::create(['owner_type' => 'hospital', 'owner_id' => $requester->id, 'balance' => 50000, 'held' => 15000, 'currency' => 'NGN', 'status' => 'active']);
        $this->apiOpen = Booking::create($base + ['status' => 'en_route', 'source' => 'api', 'requester_hospital_id' => $requester->id]);
        OrgWalletHold::create(['org_wallet_id' => $this->orgWallet->id, 'booking_id' => $this->apiOpen->id, 'amount' => 15000, 'status' => 'held']);

        Ambulance::create(['hospital_id' => $this->hospital->id, 'plate_number' => 'LAG-1', 'type' => 'standard', 'status' => 'on_trip']);
        Notification::create(['notifiable_type' => 'patient', 'notifiable_id' => $this->patient->id, 'title' => 'Trip', 'body' => 'x', 'data' => ['booking_id' => $this->done->id]]);
        Notification::create(['notifiable_type' => 'patient', 'notifiable_id' => $this->patient->id, 'title' => 'Welcome', 'body' => 'x']);
    }

    public function test_preview_changes_nothing(): void
    {
        $this->artisan('fobtad:clear-test-bookings')->assertSuccessful();
        $this->assertEquals(2, Booking::count());
    }

    public function test_it_deletes_bookings_and_related_records_only(): void
    {
        $this->artisan('fobtad:clear-test-bookings --confirm --no-backup')->assertSuccessful();

        $this->assertEquals(0, Booking::count() + Payment::count() + Earning::count() + OrgWalletHold::count());
        $this->assertEquals([50000, 0], [(float) $this->orgWallet->fresh()->balance, (float) $this->orgWallet->fresh()->held]);
        $this->assertEquals('available', Ambulance::first()->status);
        $this->assertEquals(['Welcome'], Notification::pluck('title')->all());
        $this->assertEquals(5100, (float) Wallet::first()->balance);
        $this->assertEquals(1, Patient::count());
        $this->assertEquals(2, Hospital::count());
    }

    public function test_it_refuses_when_a_booking_was_paid_live(): void
    {
        Payment::first()->update(['paystack_response' => ['domain' => 'live']]);
        $this->artisan('fobtad:clear-test-bookings --confirm --no-backup')->assertFailed();
        $this->assertEquals(2, Booking::count());
    }
}
