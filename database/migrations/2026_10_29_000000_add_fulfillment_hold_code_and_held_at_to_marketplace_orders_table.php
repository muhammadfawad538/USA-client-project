<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Track why an order was held and when it was first held.
     *
     * fulfillment_hold_code  the classified reason (MAPPING_MISSING, etc.)
     * fulfillment_held_at    when the order first entered 'held' status
     *
     * Both are nullable: existing held orders get null, new holds are stamped.
     * Cleared when the order becomes purchased/delivered.
     */
    public function up(): void
    {
        Schema::table('marketplace_orders', function (Blueprint $table) {
            $table->string('fulfillment_hold_code', 32)->nullable()->after('fulfillment_error');
            $table->timestamp('fulfillment_held_at')->nullable()->after('fulfillment_hold_code');
        });
    }

    public function down(): void
    {
        Schema::table('marketplace_orders', function (Blueprint $table) {
            $table->dropColumn(['fulfillment_hold_code', 'fulfillment_held_at']);
        });
    }
};