<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * DV Gift Cards: our own stored value, redeemable only in our shop.
 *
 * From the brand portfolio: "These cards can only be redeemed inside DigVault Store
 * ... the consumer should be able to review the remaining balance on the gift card and
 * use what remains as part of their checkout."
 *
 * Two things follow from "use what remains", and they shape the schema.
 *
 * A card holds a *balance*, not a value, because it is spent across several orders.
 * And every movement is a row, because a balance without a history cannot answer a
 * dispute — and a dispute about a gift card is a dispute about money we already took.
 *
 * The code is stored hashed. It is a bearer instrument: whoever reads it can spend it,
 * so a database copy should not be enough to drain every card. Only the last four
 * characters are kept in the clear, which is what lets a customer recognise their own
 * card in a list.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gift_cards', function (Blueprint $table) {
            $table->id();

            $table->string('code_hash', 64)->unique();
            $table->string('code_last_four', 8);

            $table->decimal('initial_balance', 12, 2);
            $table->decimal('balance', 12, 2);
            $table->string('currency', 3);

            // Who bought it, and who holds it. Different people, usually — that is
            // rather the point of a gift card.
            $table->foreignId('purchased_by')->nullable()->constrained('customers')->nullOnDelete();
            $table->foreignId('claimed_by')->nullable()->constrained('customers')->nullOnDelete();

            $table->string('status', 16)->default('active');
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->index(['claimed_by', 'status']);
        });

        Schema::create('gift_card_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gift_card_id')->constrained()->cascadeOnDelete();

            // issue | redeem | refund | adjust
            $table->string('type', 12);

            // Negative when value leaves the card. The sign carries the meaning so a
            // reader does not have to know every type to make the ledger add up.
            $table->decimal('amount', 12, 2);
            $table->decimal('balance_after', 12, 2);

            $table->string('description', 191)->nullable();
            $table->string('reference', 191)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gift_card_movements');
        Schema::dropIfExists('gift_cards');
    }
};
