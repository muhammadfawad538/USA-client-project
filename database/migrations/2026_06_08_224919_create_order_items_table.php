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
        Schema::create('order_items', function (Blueprint $table) {

            $table->id();

            $table->foreignId('order_id')
                ->constrained()
                ->cascadeOnDelete();

            $table->foreignId('product_id')
                ->nullable()
                ->constrained()
                ->nullOnDelete();

            $table->string('product_slug');

            $table->string('product_name');

            $table->string('brand')
                ->nullable();

            $table->string('product_type')
                ->nullable();

            $table->string('region')
                ->nullable();

            $table->string('redeem_type')
                ->nullable();

            $table->integer('amount')
                ->default(1);

            $table->string('price_currency')
                ->nullable();

            $table->decimal('single_price_amount', 18, 8)
                ->default(0);

            $table->decimal('total_price_amount', 18, 8)
                ->default(0);

            $table->decimal('total_price_vat', 18, 8)
                ->default(0);

            $table->decimal('total_price_incl_vat', 18, 8)
                ->default(0);

            $table->decimal('face_value_amount', 18, 8)
                ->nullable();

            $table->string('face_value_currency')
                ->nullable();

            $table->integer('lines_completed')
                ->default(0);

            $table->json('provider_response')
                ->nullable();

            $table->timestamps();

            $table->unique([
                'order_id',
                'product_slug'
            ]);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('order_items');
    }
};
