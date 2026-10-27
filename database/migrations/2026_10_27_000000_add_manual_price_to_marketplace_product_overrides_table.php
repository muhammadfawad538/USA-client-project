<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A manual retail price, scoped to one product on one marketplace --
     * the client's own ask: "changing a price manually for a product... a
     * price change for a g2a offer doesn't affect any other marketplace
     * offer, and vice versa."
     *
     * Deliberately not the same thing as locked_value/locked_value_currency
     * on this same table (that pair is a face value pinned for *matching*
     * purposes, not a retail price), and deliberately not Product's own
     * is_edited/retail_value either -- that pair is read by PricingEngine
     * with no marketplace context at all, so setting it for one
     * marketplace silently changes every other marketplace's price too.
     * See PricingEngine::price() for how this is read before that global
     * fallback.
     */
    public function up(): void
    {
        Schema::table('marketplace_product_overrides', function (Blueprint $table) {
            $table->decimal('manual_price', 12, 2)->nullable()->after('search_term');
            $table->string('manual_price_currency', 3)->nullable()->after('manual_price');
        });
    }

    public function down(): void
    {
        Schema::table('marketplace_product_overrides', function (Blueprint $table) {
            $table->dropColumn(['manual_price', 'manual_price_currency']);
        });
    }
};
