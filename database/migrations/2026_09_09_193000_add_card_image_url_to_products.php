<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The dedicated landscape thumbnail for grid/card display, distinct from
 * `image_url` (the product's main cover, which is often portrait box art).
 *
 * Left null whenever no landscape alternative was found among the supplier's
 * image_url/gallery — the card partial then falls back to image_url itself,
 * same as before this column existed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('card_image_url', 1000)->nullable()->after('image_url');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('card_image_url');
        });
    }
};
