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
        Schema::create('products', function (Blueprint $table) {

            $table->id();

            $table->foreignId('brand_id')
                ->nullable()
                ->constrained()
                ->nullOnDelete();

            $table->string('slug')->unique();

            $table->string('name');

            $table->string('beneficial_currency')
                ->nullable();

            $table->boolean('is_virtual')
                ->default(false);

            $table->boolean('is_available')
                ->default(false);

            $table->boolean('live_feed')
                ->default(false);

            $table->string('list_currency')
                ->nullable();

            $table->decimal('retail_value', 15, 2)
                ->nullable();

            $table->string('brand_slug')
                ->nullable();

            $table->string('category')
                ->nullable();

            $table->string('redeem_type')
                ->nullable();

            $table->string('brand_name')
                ->nullable();

            $table->boolean('has_global_reward')
                ->default(false);

            $table->string('price_currency')
                ->nullable();

            $table->boolean('is_selectable_value')
                ->default(false);

            $table->json('api_response')
                ->nullable();

            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('products');
    }
};