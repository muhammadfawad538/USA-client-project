<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Vault subscriptions (Silver/Gold/Diamond).
 *
 * No payment gateway is wired up yet, so a subscription here is a state, not a
 * charge: `status` and the period columns are what everything else (perks, the
 * loyalty multiplier, the monthly credit rollover) reads to decide what a
 * customer is entitled to right now.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();

            // silver | gold | diamond — see config/subscriptions.php for the perks
            // each one carries.
            $table->string('tier', 16);

            // active | cancelled | expired
            $table->string('status', 16)->default('active');

            $table->decimal('price_amount', 10, 2);
            $table->string('currency', 3);

            $table->timestamp('current_period_starts_at');
            $table->timestamp('current_period_ends_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();

            $table->timestamps();

            $table->index(['customer_id', 'status']);
            $table->index(['status', 'current_period_ends_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscriptions');
    }
};
