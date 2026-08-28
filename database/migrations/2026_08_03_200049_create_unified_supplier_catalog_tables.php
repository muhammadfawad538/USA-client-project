<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-supplier pricing — plan Phase 2a Step 3, and the table Step 5's routing
 * engine queries.
 *
 * The plan sketches a single flat "unified product" table, but its field list mixes
 * product identity (name, platform, region, type) with per-supplier facts (sku,
 * cost, stock) — and the whole premise of least-cost routing is one product being
 * carried by several suppliers at once. Flat, every supplier row would repeat the
 * identity and there would be nothing for "cheapest supplier for this product" to
 * group by.
 *
 * So the identity columns are added to the existing `products` table, which the
 * admin UI, the G2G listing job and the order webhook already read from, and the
 * per-supplier facts live in their own table beside it:
 *
 *   products                 one row per real product
 *   supplier_product_offers  one row per (product, supplier)
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            // Stable identity derived from the normalized attributes, so the same
            // product resolves to one row across suppliers and across syncs.
            $table->string('unified_key', 191)->nullable()->unique()->after('slug');

            // PC / PlayStation / Xbox / Nintendo, or null when not platform-bound.
            $table->string('platform', 32)->nullable()->after('category');
            // Canonical region code: GLOBAL, GB, US, DE ...
            $table->string('region_code', 32)->nullable()->after('platform');
            // Gift Card / Game Key / eSIM / Software / Mobile Top-Up.
            $table->string('product_type', 32)->nullable()->after('region_code');

            $table->index(['region_code', 'platform']);
        });

        Schema::create('supplier_product_offers', function (Blueprint $table) {
            $table->id();

            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();

            // Connector key: relograde, zendit, reloadly, keybin, codeswholesale, brolexy.
            $table->string('supplier_key', 32);
            $table->string('supplier_sku', 191);

            $table->decimal('cost_price', 12, 4);
            $table->string('currency', 10);

            // Normalized to one currency so offers from different suppliers are
            // actually comparable — several of these price in local currency.
            $table->decimal('cost_price_usd', 12, 4)->nullable();

            $table->boolean('stock_available')->default(true);
            $table->unsignedInteger('stock_quantity')->nullable();

            // Set when a supplier is paused — e.g. a CodesWholesale risk postback,
            // or a Keybin merchant dropping below the rating threshold. Paused
            // offers stay visible for auditing but must never be routed to.
            $table->boolean('is_paused')->default(false);
            $table->string('paused_reason', 255)->nullable();

            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();

            // A supplier lists any given SKU once.
            $table->unique(['supplier_key', 'supplier_sku']);

            // The routing query: cheapest in-stock offer for a product. Ordered so
            // the index alone can satisfy the filter and the sort.
            $table->index(['product_id', 'stock_available', 'is_paused', 'cost_price_usd'], 'routing_lookup_idx');
            $table->index('last_synced_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('supplier_product_offers');

        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['region_code', 'platform']);
            $table->dropUnique(['unified_key']);
            $table->dropColumn(['unified_key', 'platform', 'region_code', 'product_type']);
        });
    }
};
