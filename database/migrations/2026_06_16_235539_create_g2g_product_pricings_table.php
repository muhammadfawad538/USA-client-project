<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('g2g_product_pricings', function (Blueprint $table) {
            $table->id();
            $table->string('product_id', 100)->index();
            $table->string('currency', 10)->default('USD');
            $table->decimal('recommended_price', 10, 2)->nullable();
            $table->decimal('last_transaction_price', 10, 2)->nullable();
            $table->json('lowest_prices')->nullable();
            $table->json('query_attributes')->nullable();
            $table->timestamps();

            $table->unique(['product_id'], 'g2g_prod_pricing_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('g2g_product_pricings');
    }
};