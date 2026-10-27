<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When payment was actually confirmed for this order -- set only from
     * G2GWebhookController::processOrderConfirmed() (G2G's order.confirmed
     * event) and G2AReservationService's own order step, never guessed from
     * an order_status/order_payment_status string.
     *
     * FulfilmentRecovery::canRetry() reads this so the manual "Retry" button
     * on the Orders screen cannot be used to buy from a supplier for an
     * order that was only ever saved (order.created), not actually paid for
     * -- the same risk the automatic webhook path was already fixed for.
     */
    public function up(): void
    {
        Schema::table('marketplace_orders', function (Blueprint $table) {
            $table->timestamp('payment_confirmed_at')->nullable()->after('order_payment_status');
        });
    }

    public function down(): void
    {
        Schema::table('marketplace_orders', function (Blueprint $table) {
            $table->dropColumn('payment_confirmed_at');
        });
    }
};
