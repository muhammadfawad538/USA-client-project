<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The storefront's own category, separate from whatever the supplier called it.
 *
 * `products.category` holds the supplier's wording and stays that way, because it is
 * what the supplier's support desk will recognise when something needs chasing. This
 * is the canonical one of the seven from the brand portfolio, and it is what the
 * sync rules and the storefront navigation are built on.
 *
 * The exclusion reason travels with it: game keys and gaming gift cards may only be
 * sold worldwide-redeemable, so region-locked stock is catalogued with the reason it
 * cannot be listed rather than dropped and forgotten.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('store_category', 32)->nullable()->after('category')->index();
            $table->string('sync_excluded_reason', 191)->nullable()->after('store_category');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['store_category']);
            $table->dropColumn(['store_category', 'sync_excluded_reason']);
        });
    }
};
