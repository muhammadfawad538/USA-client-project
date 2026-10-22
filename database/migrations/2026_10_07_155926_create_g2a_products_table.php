<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * G2A's own seller-facing product catalogue (GET /v1/products), cached
 * locally the same way g2g_products already is -- confirmed fields, from a
 * live sandbox read: id (the same numeric-string format createOffer()'s own
 * productId already expects), name, region, platform, publisher, qty,
 * categories. region/platform/publisher are genuinely sparse on G2A's own
 * side (confirmed empty-string for some sandbox rows), not a sign of a
 * missing column -- kept nullable rather than required.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('g2a_products', function (Blueprint $table) {
            $table->id();
            $table->string('product_id', 191)->unique();

            $table->string('name');
            $table->string('region', 191)->nullable();
            $table->string('platform', 191)->nullable();
            $table->string('publisher', 191)->nullable();
            $table->unsignedInteger('qty')->nullable();
            $table->json('categories')->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('g2a_products');
    }
};
