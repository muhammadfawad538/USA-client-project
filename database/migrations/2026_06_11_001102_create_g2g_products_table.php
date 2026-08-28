<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('g2g_products', function (Blueprint $table) {
            $table->id();
            $table->string('product_id', 191)->unique();
            $table->string('service_id', 191);
            $table->string('brand_id', 191);
            $table->string('category_id', 191)->nullable();
            
            $table->string('product_name');
            $table->string('service_name')->nullable();
            $table->string('brand_name')->nullable();
            $table->string('region_name')->nullable();
            $table->timestamps();

            $table->index('service_id');
            $table->index('brand_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('g2g_products');
    }
};