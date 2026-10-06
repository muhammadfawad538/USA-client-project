<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A claim for the G2G "submit purchased codes" step, on the same idiom as
     * fulfillment_claimed_at guards the supplier purchase: whoever atomically claims
     * g2g_delivery_submitted_at is the one call allowed to POST the codes to G2G, so
     * two overlapping order.api_delivery webhooks cannot both submit.
     */
    public function up(): void
    {
        Schema::table('marketplace_orders', function (Blueprint $table) {
            $table->string('g2g_delivery_id', 191)->nullable()->after('fulfillment_error');
            $table->string('g2g_delivery_status', 20)->nullable()->after('g2g_delivery_id');
            $table->timestamp('g2g_delivery_submitted_at')->nullable()->after('g2g_delivery_status');
            $table->text('g2g_delivery_error')->nullable()->after('g2g_delivery_submitted_at');

            $table->index('g2g_delivery_status');
        });
    }

    public function down(): void
    {
        Schema::table('marketplace_orders', function (Blueprint $table) {
            $table->dropIndex(['g2g_delivery_status']);
            $table->dropColumn([
                'g2g_delivery_id',
                'g2g_delivery_status',
                'g2g_delivery_submitted_at',
                'g2g_delivery_error',
            ]);
        });
    }
};
