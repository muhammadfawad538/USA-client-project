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
        // Operator-set overrides. Consulted before the matcher runs, so a product
        // the matcher cannot resolve can be pinned by hand once and stay pinned.
        Schema::create('g2g_product_overrides', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->string('g2g_product_id', 191);
            $table->string('g2g_product_name', 255)->nullable();
            $table->string('created_by', 191)->nullable();
            $table->text('note')->nullable();
            $table->timestamps();

            // One override per product: the whole point is an unambiguous answer.
            $table->unique('product_id');
            $table->index('g2g_product_id');
        });

        // Review queue for products the matcher declined to guess at. The plan asks
        // for unmatched products to be logged clearly rather than silently dropped.
        Schema::create('g2g_match_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->string('product_name', 255);
            $table->string('parsed_brand', 191)->nullable();
            $table->string('parsed_region', 32)->nullable();
            $table->decimal('best_score', 5, 4)->default(0);
            $table->string('best_candidate_id', 191)->nullable();
            $table->string('best_candidate_name', 255)->nullable();
            $table->string('runner_up_name', 255)->nullable();
            $table->unsignedInteger('candidate_count')->default(0);
            $table->text('reason')->nullable();
            $table->string('status', 20)->default('pending');
            $table->timestamps();

            // Re-running the sync should refresh a product's review row, not stack
            // up a new one on every attempt.
            $table->unique('product_id');
            $table->index('status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('g2g_match_reviews');
        Schema::dropIfExists('g2g_product_overrides');
    }
};
