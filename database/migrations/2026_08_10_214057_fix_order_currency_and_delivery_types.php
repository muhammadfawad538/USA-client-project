<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two client-reported issues, 10 Aug.
 *
 * 1. Order currency was being misreported.
 *
 *    `checkout_currency` and `offer_currency` were never written, so the fields
 *    that record what the buyer actually paid in were always null. The `currency`
 *    column fell back to a hardcoded 'USD', while the supplier payment currency
 *    fell back separately to 'eur' — so a single order could be *recorded* in one
 *    currency and *purchased* in another, and an AUD sale could appear as USD.
 *
 *    Invoices are generated from order history, so a wrong currency converts at a
 *    wrong rate and misstates income. `currency` therefore becomes nullable: an
 *    unknown currency must read as unknown, not as a confident wrong answer.
 *
 * 2. Delivery was assumed to be a CD key.
 *
 *    Publishers deliver digital goods in several ways and change how they do it.
 *    Storing a bare code string means a new delivery method needs a schema change,
 *    so deliveries get their own table with an explicit type.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('g2g_orders', function (Blueprint $table) {
            // 'MYR' was the column default, which is how an order with no stated
            // currency could silently acquire one.
            $table->string('currency', 10)->nullable()->default(null)->change();

            // Set when the marketplace did not tell us what the buyer paid in.
            // Such an order must not be fulfilled until a human resolves it.
            $table->boolean('currency_unresolved')->default(false)->after('checkout_currency');
        });

        Schema::create('order_deliveries', function (Blueprint $table) {
            $table->id();

            // Which marketplace order this delivery belongs to.
            $table->string('marketplace', 16)->default('g2g');
            $table->string('order_reference', 191);
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();

            /**
             * How the item reaches the buyer.
             *
             * text_code        a key or PIN typed in by the buyer
             * redemption_url   a link the buyer opens to claim the item
             * oauth_callback   a callback link the publisher redeems against
             *
             * Kept as a string rather than an enum so a new method the publishers
             * invent needs no migration.
             */
            $table->string('delivery_type', 32)->default('text_code');

            // The delivered value itself. Long enough for a URL with a signed
            // token, not just a short key.
            $table->text('delivery_value');

            /**
             * A hash of the delivered value, existing only so the unique index below
             * can exist — MySQL cannot index a TEXT column without a prefix length,
             * and a prefix would collide on two redemption URLs sharing a stem.
             *
             * The uniqueness matters: G2G retries webhook deliveries, and a retry
             * that got as far as recording deliveries must not write the same code
             * twice. A unique constraint settles that in the database rather than in
             * a check-then-insert that two concurrent requests can both pass.
             */
            $table->char('delivery_hash', 64);

            // Anything the delivery method needs alongside the value — an expiry,
            // a redemption region, callback parameters.
            $table->json('delivery_meta')->nullable();

            $table->string('supplier_key', 32)->nullable();
            $table->string('supplier_reference', 191)->nullable();

            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();

            $table->index(['marketplace', 'order_reference']);
            $table->index('delivery_type');

            $table->unique(
                ['marketplace', 'order_reference', 'delivery_hash'],
                'order_deliveries_unique_per_order'
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('order_deliveries');

        Schema::table('g2g_orders', function (Blueprint $table) {
            $table->dropColumn('currency_unresolved');
            $table->string('currency', 10)->default('MYR')->nullable(false)->change();
        });
    }
};
