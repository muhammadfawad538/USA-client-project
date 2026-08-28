<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which walk of the catalogue last saw each offer.
 *
 * Retirement used to work from a list of ids one job had collected in memory. That
 * only holds while a whole catalogue fits in a single job, and Keybin's does not: it
 * is walked in slices, and no slice sees more than its own pages.
 *
 * A timestamp comparison was the obvious replacement and the wrong one. Two runs in
 * the same second are indistinguishable, and "did the supplier drop this product" is
 * not a question to answer on a clock's resolution. A run's own id is exact.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplier_product_offers', function (Blueprint $table) {
            $table->string('last_sync_run', 40)->nullable()->after('last_synced_at');
            $table->index(['supplier_key', 'last_sync_run'], 'offers_supplier_sync_run_idx');
        });
    }

    public function down(): void
    {
        Schema::table('supplier_product_offers', function (Blueprint $table) {
            $table->dropIndex('offers_supplier_sync_run_idx');
            $table->dropColumn('last_sync_run');
        });
    }
};
