<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('g2g_offers', function (Blueprint $table) {
            $table->id();
            $table->string('offer_id')->unique();
            $table->string('seller_id')->nullable(); 
            $table->string('product_id');
            $table->string('service_id');
            $table->string('brand_id');
            $table->string('region_id')->nullable();
            
            $table->string('offer_title')->nullable();
            $table->string('status')->default('live'); 
            $table->string('delivery_speed')->nullable();
            
            $table->decimal('unit_price', 15, 4); 
            $table->string('currency', 10)->default('MYR'); 
            
            $table->integer('min_qty')->default(1);  
            $table->integer('available_qty')->default(0);
            $table->integer('api_qty')->default(0);  
            $table->integer('low_stock_alert_qty')->default(10);

            $table->json('wholesale_details')->nullable(); 
            $table->json('other_pricing')->nullable(); 
            $table->json('offer_attributes')->nullable();
            
            $table->timestamps();

            $table->index(['service_id', 'brand_id', 'product_id']);
            $table->index('status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('g2g_offers');
    }
};