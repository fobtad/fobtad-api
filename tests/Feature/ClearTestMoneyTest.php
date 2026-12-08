<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Earning;
use App\Models\Hospital;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ClearTestMoneyTest extends TestCase
{
    use RefreshDatabase;

    private Wallet $wallet;
    private Booking $done;
    private Booking $open;

    protected function setUp(): void
    {
        parent::setUp();
        $hospital = Hospital::create(['name' => 'H', 'email' => 'h@t.test', 'phone' => '1', 'address' => 'Lagos', 'status' => 'active']);
        $patient = Patient::create(['first_name' => 'P', 'last_name' => 'A', 'email' => 'p@t.test', 'phone' => '01', 'password' => Hash::make('x')]);
        $this->wallet = Wallet::create(['patient_id' => $patient->id, 'balance' => 50000, 'currency' => 'NGN', 'status' => 'active']);
        $this->wallet->transactions()->create(['type' => 'credit', 'amount' => 50000, 'reference' => 'FND-1', 'source' => 'paystack_checkout', 'status' => 'success', 'meta' => ['domain' => 'test']]);

        $base = ['patient_id' => $patient->id, 'hospital_id' => $hospital->id, 'type' => 'emergency', 'pickup_address' => 'VI', 'fare' => 10000];
        $this->done = Booking::create($base + ['status' => 'completed']);
        $this->done->update(['payment_status' => 'paid', 'amount_paid' => 10000]);
        $this->open = Booking::create($base + ['status' => 'pending']);

        Payment::create(['booking_id' => $this->done->id, 'patient_id' => $patient->id, 'reference' => 'PAY-1', 'amount' => 10000, 'method' => 'card', 'status' => 'success', 'paystack_response' => ['domain' => 'test']]);
        Earning::create(['booking_id' => $this->done->id, 'payee_type' => 'hospital', 'payee_id' => $hospital->id, 'gross' => 10000, 'commission_percent' => 10, 'commission' => 1000, 'net' => 9000]);
    }

    public function test_it_only_shows_what_it_would_clear_without_confirm(): void
    {
        $this->artisan('fobtad:clear-test-money')->assertSuccessful();

        $this->assertEquals(50000, $this->wallet->fresh()->balance);
        $this->assertEquals(1, Payment::count());
    }

    public function test_it_clears_test_money_and_keeps_bookings(): void
    {
        $this->artisan('fobtad:clear-test-money --confirm --no-backup')->assertSuccessful();

        $this->assertEquals(0, $this->wallet->fresh()->balance);
        $this->assertEquals(0, WalletTransaction::count() + Payment::count() + Earning::count());
        $this->assertEquals(['waived', 0.0], [$this->done->fresh()->payment_status, (float) $this->done->fresh()->amount_paid]);
        $this->assertEquals('unpaid', $this->open->fresh()->payment_status);
        $this->assertEquals(2, Booking::count());
    }

    public function test_it_refuses_once_a_live_payment_exists(): void
    {
        Payment::first()->update(['paystack_response' => ['domain' => 'live']]);

        $this->artisan('fobtad:clear-test-money --confirm --no-backup')->assertFailed();
        $this->assertEquals(50000, $this->wallet->fresh()->balance);
    }

    public function test_it_clears_nothing_when_the_backup_fails(): void
    {
        config(['services.backup.passphrase' => null]);

        $this->artisan('fobtad:clear-test-money --confirm')->assertFailed();
        $this->assertEquals(50000, $this->wallet->fresh()->balance);
    }
}
