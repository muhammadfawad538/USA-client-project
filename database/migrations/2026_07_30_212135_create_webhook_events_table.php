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
        Schema::create('webhook_events', function (Blueprint $table) {
            $table->id();
            $table->string('marketplace', 32)->default('g2g');
            $table->string('event_id', 191);
            $table->string('event_type', 64)->nullable();
            $table->string('order_id', 191)->nullable();
            $table->string('status', 20)->default('processing');
            $table->json('payload')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            // The dedupe guarantee. A duplicate delivery hits this constraint and is
            // rejected by the database, which is race safe in a way a SELECT-then-INSERT
            // check is not — two concurrent deliveries cannot both pass it.
            $table->unique(['marketplace', 'event_id']);
            $table->index(['marketplace', 'order_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('webhook_events');
    }
};
