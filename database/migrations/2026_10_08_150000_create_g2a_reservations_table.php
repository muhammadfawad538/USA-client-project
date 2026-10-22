<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * G2A's confirmed Merchant API contract: G2A calls POST /reservation on
     * DigVault (an array of {product_id, quantity, additional_data}), then
     * PUT/DELETE /reservation/{reservation_id} to renew/release it, then
     * POST /order {reservation_id, g2a_order_id} to confirm, then polls
     * GET /order/{order_id}/inventory until the keys are ready.
     *
     * One row per reservation; its line items are kept as JSON rather than a
     * second table -- a reservation's item count is small and nothing here
     * needs to query across items relationally, only read/write the whole
     * set together each time the reservation is touched.
     *
     * `items` holds, per entry: g2a_product_id (what G2A sent), quantity,
     * additional_data (opaque, G2A's own field, passed through unexamined),
     * product_id (our own resolved Product, set once at reservation time --
     * see G2AReservationService::reserve()), and marketplace_order_id (set
     * once POST /order creates the matching marketplace_orders row).
     */
    public function up(): void
    {
        Schema::create('g2a_reservations', function (Blueprint $table) {
            $table->id();
            $table->string('reservation_id', 64)->unique();
            $table->string('status', 20)->default('reserved');
            $table->json('items');
            $table->timestamp('expires_at');
            $table->string('g2a_order_id', 191)->nullable()->unique();
            $table->timestamps();

            $table->index('status');
            $table->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('g2a_reservations');
    }
};
