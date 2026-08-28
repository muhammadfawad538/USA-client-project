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
        Schema::create('orders', function (Blueprint $table) {

            $table->id();

            $table->string('trx')->unique();

            $table->string('reference')->nullable();

            $table->enum('type', [
                'api',
                'portal'
            ])->nullable();

            $table->string('state')->nullable();

            $table->string('payment_status')->nullable();

            $table->string('order_status')->nullable();

            $table->boolean('is_balance_payment')
                ->default(false);

            $table->boolean('downloaded')
                ->default(false);

            $table->string('price_currency', 10)
                ->nullable();

            $table->decimal('price_amount', 18, 8)
                ->default(0);

            $table->decimal('price_vat', 18, 8)
                ->default(0);

            $table->decimal('price_incl_vat', 18, 8)
                ->default(0);

            $table->decimal('price_fx', 18, 8)
                ->default(1);

            $table->timestamp('provider_created_at')
                ->nullable();

            $table->json('provider_response')
                ->nullable();

            $table->boolean('sync_seen')
                ->default(false);

            $table->softDeletes();

            $table->timestamps();

            $table->index('payment_status');
            $table->index('order_status');
            $table->index('provider_created_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};
