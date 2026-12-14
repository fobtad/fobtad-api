<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Waiting time recorded when a trip is completed, and the charge added to the fare for it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->unsignedSmallInteger('wait_pickup_minutes')->nullable()->after('commission_mode');
            $table->unsignedSmallInteger('wait_destination_minutes')->nullable()->after('wait_pickup_minutes');
            $table->decimal('waiting_charge', 10, 2)->default(0)->after('wait_destination_minutes');
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropColumn(['wait_pickup_minutes', 'wait_destination_minutes', 'waiting_charge']);
        });
    }
};
