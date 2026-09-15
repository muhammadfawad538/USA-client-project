<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tracks one-time, claimable subscription perks (the Gold/Diamond DV Gift Card)
 * so the same subscription cannot claim the same perk twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_perk_claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subscription_id')->constrained()->cascadeOnDelete();

            // gift_card (the only claimable perk today)
            $table->string('perk_type', 32);

            $table->foreignId('gift_card_id')->nullable()->constrained('gift_cards')->nullOnDelete();
            $table->timestamp('claimed_at');
            $table->timestamps();

            $table->unique(['subscription_id', 'perk_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_perk_claims');
    }
};
