<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The catalogue rules govern the storefront, not the marketplaces.
 *
 * `sync_excluded_reason` was built on a misreading: it blocked a region-locked game
 * key from being listed anywhere. The client corrected that on 24 Aug — G2G, G2A and
 * Eneba carry whatever we choose to sell there, unrestricted. It is the storefront,
 * which they are personally responsible for, that stays global-first and clean.
 *
 * So the decision is not "may this be listed" but "who sees this on the storefront":
 *
 *   global  shown to everyone
 *   region  shown only to customers in its own region
 *   hidden  not shown, because we cannot prove where it is redeemable
 *
 * Nothing here restricts a marketplace listing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('storefront_visibility', 16)->nullable()->after('store_category')->index();
            $table->string('storefront_note', 191)->nullable()->after('storefront_visibility');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('sync_excluded_reason');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('sync_excluded_reason', 191)->nullable()->after('store_category');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['storefront_visibility']);
            $table->dropColumn(['storefront_visibility', 'storefront_note']);
        });
    }
};
