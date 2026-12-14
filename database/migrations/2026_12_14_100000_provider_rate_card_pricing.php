<?php

use App\Models\PlatformSetting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ambulance company rate card (December 2026): BLS ₦150,000 and ALS ₦200,000 per trip,
 * paid to whoever does the trip, with FOBTAD's 10% added on top for the customer.
 * Applies to app patients and to hospitals using the partner API. Wheelchair, mortuary
 * and towing rates are left as they are. Each booking keeps the commission terms it was made under.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->decimal('commission_percent', 5, 2)->nullable()->after('fare');
            $table->string('commission_mode', 10)->nullable()->after('commission_percent');
        });

        // Bookings made before this keep the old rule (commission taken out of the fare).
        DB::table('bookings')->update(['commission_mode' => 'deduct']);

        $bls = ['base' => 150000, 'per_km' => 0, 'floor' => 150000];
        $als = ['base' => 200000, 'per_km' => 0, 'floor' => 200000];

        PlatformSetting::put('rates', array_merge(PlatformSetting::get('rates'), [
            'standard' => $bls, 'advanced' => $als, 'emergency' => $bls, 'maternal' => $bls,
        ]));
        PlatformSetting::put('partner_rates', array_merge(PlatformSetting::get('partner_rates'), [
            'standard' => $bls, 'advanced' => $als, 'emergency' => $bls, 'maternal' => $bls,
        ]));
        PlatformSetting::put('commission_mode', 'markup');
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropColumn(['commission_percent', 'commission_mode']);
        });
        PlatformSetting::put('commission_mode', 'deduct');
    }
};
