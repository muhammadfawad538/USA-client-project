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
        Schema::create('order_lines', function (Blueprint $table) {

            $table->id();

            $table->foreignId('order_item_id')
                ->constrained()
                ->cascadeOnDelete();

            $table->string('tag')
                ->unique();

            $table->string('status')
                ->nullable();

            $table->text('voucher_code')
                ->nullable();

            $table->text('voucher_serial')
                ->nullable();

            $table->text('token')
                ->nullable();

            $table->timestamp('voucher_expiry')
                ->nullable();

            $table->json('provider_response')
                ->nullable();

            $table->timestamps();

            $table->index('status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('order_lines');
    }
};
