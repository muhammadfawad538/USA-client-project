<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Subscription store credit, as a ledger rather than a balance column.
 *
 * Same reasoning as loyalty_entries: each grant carries its own remaining amount
 * and its own expiry, because credit expires three months after it was granted,
 * not three months after the account was last active.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('store_credits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subscription_id')->nullable()->constrained()->nullOnDelete();

            $table->decimal('amount', 10, 2);
            $table->decimal('amount_remaining', 10, 2);
            $table->string('currency', 3);

            // subscription_signup | subscription_monthly
            $table->string('source', 32);

            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->index(['customer_id']);
            $table->index(['expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_credits');
    }
};
