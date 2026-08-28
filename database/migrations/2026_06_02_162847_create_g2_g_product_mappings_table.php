<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('g2g_product_mappings', function (Blueprint $table) {

            $table->id();

            $table->foreignId('product_id')
                ->constrained()
                ->cascadeOnDelete();

            $table->string('g2g_offer_id')
                ->nullable();

            $table->string('g2g_inventory_id')
                ->nullable();

            $table->string('g2g_category_id')
                ->nullable();

            $table->enum('status', [
                'pending',
                'synced',
                'failed'
            ])->default('pending');

            $table->text('error')
                ->nullable();

            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('g2_g_product_mappings');
    }
};