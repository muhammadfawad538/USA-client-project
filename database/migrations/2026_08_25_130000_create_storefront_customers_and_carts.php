<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Storefront customers, and their baskets.
 *
 * Deliberately a separate table from `users`, not a role on it. The client asked for
 * the storefront to be its own environment with its own login, and the reason is a
 * security one rather than a tidiness one: a shopper and an operator who share a
 * table share a login form, a password reset flow and a session guard, and one
 * mistake in a policy then exposes supplier credentials and pricing to whoever
 * registered on the shop this morning.
 *
 * Carts belong to a session before they belong to anyone. A shopper fills a basket
 * and then decides whether to register, so the cart is keyed by session token and
 * adopted by a customer when they sign in.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->timestamp('email_verified_at')->nullable();

            // What they were shopping as. Kept so a returning customer sees the same
            // catalogue and prices they left, rather than reverting to global/EUR.
            $table->string('region', 8)->nullable();
            $table->string('currency', 3)->nullable();

            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('carts', function (Blueprint $table) {
            $table->id();

            // A basket exists before its owner does.
            $table->string('session_token', 64)->unique();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();

            $table->timestamps();
        });

        Schema::create('cart_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cart_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('quantity')->default(1);

            /*
             * What the shopper was shown, held against the product.
             *
             * A basket that only stored a product id would silently reprice itself
             * whenever a supplier moved, so a customer could see one number on the
             * page and another at checkout. The price is confirmed against the live
             * one before payment; this is what was promised.
             */
            $table->decimal('unit_price', 12, 2);
            $table->string('currency', 3);

            $table->timestamps();

            // One line per product. Adding the same item again adjusts the quantity.
            $table->unique(['cart_id', 'product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cart_items');
        Schema::dropIfExists('carts');
        Schema::dropIfExists('customers');
    }
};
