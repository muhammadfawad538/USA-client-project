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
        Schema::create('g2g_orders', function (Blueprint $table) {
            $table->id();
            
            // Core Identity Mappings
            $table->string('order_id')->unique();
            $table->string('seller_store_name')->nullable();
            $table->string('seller_id')->nullable();
            $table->string('buyer_id')->nullable();
            $table->string('order_status')->nullable();
            
            // Financial & Commercial Metrics
            $table->decimal('amount', 12, 2)->default(0.00);
            $table->decimal('unit_price', 12, 2)->default(0.00);
            $table->string('currency', 10)->default('MYR');
            
            // Operational Quantities Parameters
            $table->integer('purchased_qty')->default(0);
            $table->integer('delivered_qty')->default(0);
            $table->integer('refunded_qty')->default(0);
            $table->integer('defected_qty')->default(0);
            $table->integer('replacement_qty')->default(0);
            
            // Remote G2G API Unix Timestamps Channels
            $table->timestamp('api_created_at')->nullable();
            $table->timestamp('api_updated_at')->nullable();
            
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('g2g_orders');
    }
};