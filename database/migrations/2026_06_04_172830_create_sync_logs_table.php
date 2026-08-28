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
        Schema::create('sync_logs', function (Blueprint $table) {

            $table->id();

            $table->string('provider', 50);
            $table->string('type', 50);
            $table->string('entity', 100);

            $table->string('entity_id')->nullable();

            $table->string('reference_slug')->nullable();
            $table->string('reference_name')->nullable();

            $table->integer('total_count')->default(0);
            $table->integer('created_count')->default(0);
            $table->integer('updated_count')->default(0);
            $table->integer('skipped_count')->default(0);
            $table->integer('failed_count')->default(0);

            $table->enum('status', [
                'running', 'success', 'failed', 'skipped', 'stopped' ,
            ])->default('success');

            $table->text('message')->nullable();

            $table->json('payload')->nullable();

            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();

            $table->timestamps();

            $table->index('provider');
            $table->index('type');
            $table->index('entity');
            $table->index('status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sync_logs');
    }
};