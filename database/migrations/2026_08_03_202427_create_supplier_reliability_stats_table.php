<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-supplier delivery record.
 *
 * The plan's routing rules call for breaking a price tie by "supplier with higher
 * historical reliability", which needs somewhere to keep that history. Also gives
 * operators an answer to "which supplier keeps failing", which the sync logs only
 * hint at.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('supplier_reliability_stats', function (Blueprint $table) {
            $table->id();
            $table->string('supplier_key', 32)->unique();

            $table->unsignedInteger('successful_orders')->default(0);
            $table->unsignedInteger('failed_orders')->default(0);

            // Counted apart from failures on purpose. An indeterminate result may
            // have taken money, so it is a worse signal than a clean refusal and
            // must not be averaged in with one.
            $table->unsignedInteger('indeterminate_orders')->default(0);

            $table->timestamp('last_success_at')->nullable();
            $table->timestamp('last_failure_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('supplier_reliability_stats');
    }
};
