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
        Schema::create('order_sync_logs', function (Blueprint $table) {

            $table->id();

            $table->integer('created_count')
                ->default(0);

            $table->integer('updated_count')
                ->default(0);

            $table->integer('deleted_count')
                ->default(0);

            $table->integer('failed_count')
                ->default(0);

            $table->string('status');

            $table->longText('message')
                ->nullable();

            $table->json('payload')
                ->nullable();

            $table->timestamp('started_at');

            $table->timestamp('completed_at')
                ->nullable();

            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('order_sync_logs');
    }
};
