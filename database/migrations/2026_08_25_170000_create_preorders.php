<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pre-orders: titles a customer reserves before they exist.
 *
 * The client's ask: "Purchasing games that are releasing yet, allows customers to
 * secure new titles before it launches to market", following the catalogue filters,
 * pushed to the storefront on release, and fulfilling reservations placed beforehand.
 *
 * Unreleased titles were being dropped at import, and rightly so for the
 * marketplaces: a G2G buyer expects a key immediately and would open a dispute. They
 * are now imported and flagged instead, kept off the marketplaces and shown only in
 * the storefront's pre-order section.
 *
 * A reservation holds the price it was taken at. A pre-order's whole promise is
 * today's price for tomorrow's release, so repricing it at launch would break the one
 * thing the customer agreed to.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->date('release_date')->nullable()->after('publisher');

            // Flagged rather than filtered out, so the catalogue can show what is
            // coming without a marketplace ever listing it.
            $table->boolean('is_preorder')->default(false)->after('release_date')->index();
        });

        Schema::create('preorders', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 20)->unique();

            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();

            $table->unsignedInteger('quantity')->default(1);

            // The price agreed at reservation, which is the point of a pre-order.
            $table->decimal('unit_price', 12, 2);
            $table->string('currency', 3);

            // reserved | ready | fulfilled | cancelled
            $table->string('status', 16)->default('reserved');

            $table->timestamp('released_at')->nullable();
            $table->timestamp('fulfilled_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'product_id']);
            $table->unique(['customer_id', 'product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('preorders');

        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['is_preorder']);
            $table->dropColumn(['release_date', 'is_preorder']);
        });
    }
};
