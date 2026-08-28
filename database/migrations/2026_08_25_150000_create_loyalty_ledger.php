<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * DV Gold, as a ledger rather than a balance column.
 *
 * A single number on the customer row cannot answer the question the client's own
 * policy asks: points expire six months after they were earned, so the system has to
 * know *when* each point was earned, not merely how many there are.
 *
 * So every earning is a row that carries its own remaining balance and its own expiry
 * date. Spending consumes the oldest first, which is what stops a customer losing
 * points they could have used. Every movement is auditable, which matters because
 * these are money to a customer and the first complaint will be "where did my points
 * go".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loyalty_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();

            // earn | redeem | expire | adjust
            $table->string('type', 12);

            // Positive when points arrive, negative when they leave. The sign is what
            // makes the ledger add up without the reader having to know the types.
            $table->integer('points');

            /*
             * What is left of an earning after redemptions and expiry.
             *
             * Only meaningful on `earn` rows, and it is what the balance is summed
             * from. Keeping it here rather than deriving it from the whole ledger
             * means a balance is one indexed query instead of a walk through
             * someone's entire history.
             */
            $table->integer('points_remaining')->default(0);

            $table->timestamp('expires_at')->nullable();

            // Why the points moved: an order reference, or a note for an adjustment.
            $table->string('description', 191)->nullable();
            $table->string('reference', 191)->nullable();

            $table->timestamps();

            $table->index(['customer_id', 'type']);
            $table->index(['expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loyalty_entries');
    }
};
