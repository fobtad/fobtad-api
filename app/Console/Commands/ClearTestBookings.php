<?php
// app/Console/Commands/ClearTestBookings.php
namespace App\Console\Commands;

use App\Models\Ambulance;
use App\Models\Booking;
use App\Models\Driver;
use App\Models\Earning;
use App\Models\Notification;
use App\Models\OrgWallet;
use App\Models\OrgWalletHold;
use App\Models\Paramedic;
use App\Models\Payment;
use App\Models\TowTruck;
use App\Models\Trip;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * php artisan fobtad:clear-test-bookings
 * One-off, for going live: deletes every booking made while testing, with its trips,
 * payments, earnings, hospital wallet reserves and booking notifications. Crews and
 * vehicles left "on trip" go back to available. Shows what it would delete; --confirm
 * does it, after taking a backup. Refuses if any booking was paid with live Paystack money.
 *
 * Kept: patients, hospitals, providers, staff, fleet, wallet balances and wallet history.
 */
class ClearTestBookings extends Command
{
    protected $signature = 'fobtad:clear-test-bookings {--confirm : Actually delete them} {--no-backup : Skip the backup (not recommended)}';
    protected $description = 'Delete all test bookings before going live';

    public function handle(): int
    {
        $livePaid = Payment::whereNotNull('paystack_response')->get(['booking_id', 'paystack_response'])
            ->filter(fn($p) => data_get($p->paystack_response, 'domain') === 'live');
        if ($livePaid->isNotEmpty()) {
            $refs = Booking::whereIn('id', $livePaid->pluck('booking_id'))->pluck('reference')->join(', ');
            $this->error("Refusing: these bookings were paid with live Paystack money: {$refs}");
            return self::FAILURE;
        }

        $byStatus = Booking::select('status', DB::raw('count(*) as n'))->groupBy('status')->pluck('n', 'status');
        $bySource = Booking::select('source', DB::raw('count(*) as n'))->groupBy('source')->pluck('n', 'source');
        $onTrip = fn($model) => $model::where('status', 'on_trip')->count();

        $this->table(['What', 'Count'], [
            ['Bookings (all)', Booking::count()],
            ['  by status', $byStatus->map(fn($n, $s) => "{$s}: {$n}")->join(', ') ?: '—'],
            ['  by source', $bySource->map(fn($n, $s) => ($s ?: 'app') . ": {$n}")->join(', ') ?: '—'],
            ['Trips', Trip::count()],
            ['Booking payments', Payment::count()],
            ['Partner earnings', Earning::count()],
            ['Hospital wallet reserves still held', OrgWalletHold::where('status', 'held')->count()],
            ['Booking notifications', Notification::whereNotNull('data->booking_id')->count()],
            ['Paramedics / ambulances on a trip (set back to available)', $onTrip(Paramedic::class) . ' / ' . $onTrip(Ambulance::class)],
            ['Drivers / tow trucks on a trip (set back to available)', $onTrip(Driver::class) . ' / ' . $onTrip(TowTruck::class)],
        ]);

        if (!$this->option('confirm')) {
            $this->info('Nothing changed. Run again with --confirm to delete the above.');
            return self::SUCCESS;
        }

        if (!$this->option('no-backup')) {
            $this->line('Taking a backup first...');
            if (Artisan::call('fobtad:backup') !== self::SUCCESS) {
                $this->error('Backup failed, so nothing was deleted: ' . trim(Artisan::output()));
                return self::FAILURE;
            }
            $this->line(trim(Artisan::output()));
        }

        $count = Booking::count();
        DB::transaction(function () {
            // Give back money reserved for open hospital API requests.
            OrgWalletHold::where('status', 'held')->get()->each(function ($hold) {
                OrgWallet::whereKey($hold->org_wallet_id)->decrement('held', $hold->amount);
            });
            OrgWallet::where('held', '<', 0)->update(['held' => 0]);

            OrgWalletHold::query()->delete();
            Earning::query()->delete();
            Payment::query()->delete();
            Trip::query()->delete();
            Notification::whereNotNull('data->booking_id')->delete();
            Booking::query()->delete();

            foreach ([Paramedic::class, Ambulance::class, Driver::class, TowTruck::class] as $model) {
                $model::where('status', 'on_trip')->update(['status' => 'available']);
            }
        });

        $this->info("Deleted {$count} test booking" . ($count === 1 ? '' : 's') . '.');
        return self::SUCCESS;
    }
}
