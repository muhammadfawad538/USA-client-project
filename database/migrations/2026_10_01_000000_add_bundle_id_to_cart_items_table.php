<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which bundle a cart line belongs to, if any.
 *
 * A bundle purchase becomes three ordinary cart_items rows -- one per product, at
 * the bundle's own flat price split across them -- rather than a new cart
 * architecture. This column is the only addition needed to keep those three rows
 * identifiable as one group, so they can be removed together and never silently
 * drift into three unrelated normal items.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cart_items', function (Blueprint $table) {
            $table->foreignId('bundle_id')->nullable()->after('product_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('cart_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('bundle_id');
        });
    }
};
