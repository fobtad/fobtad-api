<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hospitals requesting ambulances through FOBTAD's partner API:
 * API keys, who requested each booking, and wallet holds (reserved fares) with a credit limit.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('partner_api_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('hospital_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('prefix', 16);
            $table->string('key_hash', 64)->unique();
            $table->string('created_by')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });

        Schema::table('bookings', function (Blueprint $table) {
            $table->foreignId('requester_hospital_id')->nullable()->after('provider_id')->constrained('hospitals')->nullOnDelete();
            $table->string('external_reference', 100)->nullable()->after('requester_hospital_id');
            $table->unique(['requester_hospital_id', 'external_reference']);
        });

        Schema::table('org_wallets', function (Blueprint $table) {
            $table->decimal('held', 14, 2)->default(0)->after('balance');
            $table->decimal('credit_limit', 14, 2)->default(0)->after('held');
        });

        Schema::create('org_wallet_holds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('org_wallet_id')->constrained()->cascadeOnDelete();
            $table->foreignId('booking_id')->unique()->constrained()->cascadeOnDelete();
            $table->decimal('amount', 14, 2);
            $table->enum('status', ['held', 'captured', 'released'])->default('held');
            $table->decimal('captured_amount', 14, 2)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('org_wallet_holds');
        Schema::table('org_wallets', fn(Blueprint $table) => $table->dropColumn(['held', 'credit_limit']));
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropUnique(['requester_hospital_id', 'external_reference']);
            $table->dropConstrainedForeignId('requester_hospital_id');
            $table->dropColumn('external_reference');
        });
        Schema::dropIfExists('partner_api_keys');
    }
};
