<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A small JSON facet column for the Vault Finder banner.
 *
 * The real `platform` column only covers a tenth of the catalogue — most
 * suppliers simply don't send it — so a filter built directly on it would show
 * shoppers a near-empty list. This column holds a fallback, title-derived guess
 * (see ProductTagger) alongside a normalised product type, without touching the
 * supplier-sourced `platform`/`product_type` columns those guesses are drawn from.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->json('tags')->nullable()->after('store_category');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('tags');
        });
    }
};
