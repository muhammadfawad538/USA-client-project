<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which marketplaces a product is listed on, decided per marketplace.
 *
 * Requested by the client on 6 Aug: a product sync must not broadcast to both
 * G2G and G2A. G2A charges a fee for every offer created — by API or by hand — and
 * takes a higher commission, so pushing the catalogue there has a real cost before
 * a single sale. Listing on one marketplace therefore says nothing about the other.
 *
 * This table holds the intent and the state. Marketplace-specific detail stays
 * where it already lives (g2g_product_mappings for G2G's attribute and offer
 * plumbing); this is the shared control layer above it, so there is one place that
 * answers "should this be on sale there, and is it?".
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('marketplace_listings', function (Blueprint $table) {
            $table->id();

            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->string('marketplace', 16);

            /**
             * The explicit opt-in.
             *
             * Nothing is pushed to a marketplace unless this is true for that
             * marketplace. Defaults to false so a new product is never listed
             * anywhere by accident — which is the whole point for G2A, where
             * creating an offer costs money.
             */
            $table->boolean('is_enabled')->default(false);

            // not_listed | listed | failed | paused
            $table->string('status', 16)->default('not_listed');

            // The marketplace's own identifier for our listing, once created.
            $table->string('external_offer_id', 191)->nullable();
            $table->string('external_product_id', 191)->nullable();

            $table->decimal('listed_price', 12, 4)->nullable();
            $table->string('listed_currency', 10)->nullable();

            $table->timestamp('last_pushed_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();

            // One state per product per marketplace.
            $table->unique(['product_id', 'marketplace']);
            $table->index(['marketplace', 'is_enabled', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('marketplace_listings');
    }
};
