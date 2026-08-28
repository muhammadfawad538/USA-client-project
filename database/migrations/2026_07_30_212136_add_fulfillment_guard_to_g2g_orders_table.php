<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A second, order level guard sitting behind the webhook_events dedupe.
     *
     * webhook_events stops the same *delivery* being processed twice. These columns
     * stop the same *order* being purchased twice when two genuinely different
     * deliveries both reach the purchase path — which is possible today because
     * processOrderStatusUpdate() falls through to processOrderCreated() whenever it
     * does not already have the order stored locally.
     */
    public function up(): void
    {
        Schema::table('g2g_orders', function (Blueprint $table) {
            $table->string('fulfillment_status', 20)->nullable()->after('offer_id');
            $table->timestamp('fulfillment_claimed_at')->nullable()->after('fulfillment_status');
            $table->string('fulfillment_supplier', 32)->nullable()->after('fulfillment_claimed_at');
            $table->string('fulfillment_reference', 191)->nullable()->after('fulfillment_supplier');
            $table->text('fulfillment_error')->nullable()->after('fulfillment_reference');

            $table->index('fulfillment_status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('g2g_orders', function (Blueprint $table) {
            $table->dropIndex(['fulfillment_status']);
            $table->dropColumn([
                'fulfillment_status',
                'fulfillment_claimed_at',
                'fulfillment_supplier',
                'fulfillment_reference',
                'fulfillment_error',
            ]);
        });
    }
};
