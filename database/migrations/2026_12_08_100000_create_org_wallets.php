<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Prepaid wallets for organisations (hospitals now, providers later). Separate from
 * earnings: a wallet holds money the organisation paid in to spend on FOBTAD services;
 * earnings are money FOBTAD owes the organisation.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('org_wallets', function (Blueprint $table) {
            $table->id();
            $table->enum('owner_type', ['hospital', 'provider']);
            $table->unsignedBigInteger('owner_id');
            $table->decimal('balance', 14, 2)->default(0);
            $table->string('currency', 3)->default('NGN');
            $table->enum('status', ['active', 'frozen'])->default('active');
            $table->timestamps();
            $table->unique(['owner_type', 'owner_id']);
        });

        Schema::create('org_wallet_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('org_wallet_id')->constrained()->cascadeOnDelete();
            $table->enum('type', ['credit', 'debit']);
            $table->decimal('amount', 14, 2);
            $table->decimal('balance_before', 14, 2)->default(0);
            $table->decimal('balance_after', 14, 2)->default(0);
            $table->string('reference', 191)->unique();
            $table->string('description', 191)->nullable();
            $table->enum('source', ['card', 'bank_transfer', 'service_charge', 'refund', 'adjustment']);
            $table->enum('status', ['pending', 'success', 'failed'])->default('pending');
            $table->string('created_by')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();
        });

        Schema::create('org_virtual_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('org_wallet_id')->constrained()->cascadeOnDelete();
            $table->string('account_number', 20)->unique();
            $table->string('account_name', 191);
            $table->string('bank_name', 191);
            $table->string('bank_code', 50)->nullable();
            $table->string('paystack_id', 50)->nullable();
            $table->string('customer_code', 191)->nullable()->index();
            $table->enum('status', ['active', 'inactive'])->default('active');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('org_virtual_accounts');
        Schema::dropIfExists('org_wallet_transactions');
        Schema::dropIfExists('org_wallets');
    }
};
