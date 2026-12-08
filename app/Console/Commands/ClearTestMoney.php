<?php
// app/Console/Commands/ClearTestMoney.php
namespace App\Console\Commands;

use App\Models\Booking;
use App\Models\Earning;
use App\Models\OrgWallet;
use App\Models\OrgWalletHold;
use App\Models\OrgWalletTransaction;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\ProviderWallet;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * php artisan fobtad:clear-test-money
 * One-off, for going live on Paystack: removes the money made while testing so test
 * balances can't pay for real trips. Shows what it would clear; --confirm does it,
 * after taking a backup. Refuses once any live Paystack payment has been recorded.
 *
 * Clears: wallet balances (patients and providers), wallet transactions, payments,
 * earnings and payouts. Finished bookings are marked "waived" (nothing owed);
 * open bookings go back to unpaid. Bookings, users and everything else stay.
 */
class ClearTestMoney extends Command
{
    protected $signature = 'fobtad:clear-test-money {--confirm : Actually clear it} {--no-backup : Skip the backup (not recommended)}';
    protected $description = 'Clear test wallet balances, payments, earnings and payouts before going live';

    public function handle(): int
    {
        if ($this->hasLivePayments()) {
            $this->error('Live Paystack payments are already recorded. Refusing to clear real money.');
            return self::FAILURE;
        }

        $finished = Booking::whereIn('status', ['completed', 'cancelled'])->where(fn($q) => $q->where('payment_status', '!=', 'waived')->orWhere('amount_paid', '>', 0));
        $open = Booking::whereNotIn('status', ['completed', 'cancelled'])->where('amount_paid', '>', 0);

        $this->table(['What', 'Count', 'Amount (NGN)'], [
            ['Patient wallets with a balance', Wallet::where('balance', '!=', 0)->count(), number_format(Wallet::sum('balance'), 2)],
            ['Provider wallets with a balance', ProviderWallet::where('balance', '!=', 0)->count(), number_format(ProviderWallet::sum('balance'), 2)],
            ['Wallet transactions', WalletTransaction::count(), ''],
            ['Hospital wallets with a balance', OrgWallet::where('balance', '!=', 0)->count(), number_format(OrgWallet::sum('balance'), 2)],
            ['Hospital wallet transactions', OrgWalletTransaction::count(), ''],
            ['Payments', Payment::count(), number_format(Payment::where('status', 'success')->sum('amount'), 2) . ' paid'],
            ['Earnings', Earning::count(), number_format(Earning::sum('net'), 2) . ' net'],
            ['Payouts', Payout::count(), number_format(Payout::sum('amount'), 2)],
            ['Finished bookings to mark waived', (clone $finished)->count(), ''],
            ['Open bookings to reset to unpaid', (clone $open)->count(), ''],
        ]);

        if (!$this->option('confirm')) {
            $this->info('Nothing changed. Run again with --confirm to clear the above.');
            return self::SUCCESS;
        }

        if (!$this->option('no-backup')) {
            $this->line('Taking a backup first...');
            if (Artisan::call('fobtad:backup') !== self::SUCCESS) {
                $this->error('Backup failed, so nothing was cleared: ' . trim(Artisan::output()));
                return self::FAILURE;
            }
            $this->line(trim(Artisan::output()));
        }

        DB::transaction(function () use ($finished, $open) {
            Earning::query()->delete();
            Payout::query()->delete();
            Payment::query()->delete();
            WalletTransaction::query()->delete();
            OrgWalletTransaction::query()->delete();
            OrgWalletHold::query()->delete();
            OrgWallet::query()->update(['balance' => 0, 'held' => 0]);
            Wallet::query()->update(['balance' => 0]);
            ProviderWallet::query()->update(['balance' => 0]);
            $finished->update(['payment_status' => 'waived', 'amount_paid' => 0]);
            $open->update(['payment_status' => 'unpaid', 'amount_paid' => 0]);
        });

        $this->info('Test money cleared. All wallets are at zero.');
        return self::SUCCESS;
    }

    private function hasLivePayments(): bool
    {
        $live = fn($row, $field) => (data_get($row->{$field}, 'domain')) === 'live';

        return Payment::whereNotNull('paystack_response')->get(['paystack_response'])->contains(fn($p) => $live($p, 'paystack_response'))
            || WalletTransaction::whereNotNull('meta')->get(['meta'])->contains(fn($t) => $live($t, 'meta'))
            || OrgWalletTransaction::whereNotNull('meta')->get(['meta'])->contains(fn($t) => $live($t, 'meta'));
    }
}
