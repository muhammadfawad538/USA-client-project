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
        Schema::table('g2g_orders', function (Blueprint $table) {
            $table->string('order_payment_status')->nullable()->after('order_status');
            $table->string('offer_currency')->nullable()->after('currency');
            $table->string('checkout_currency')->nullable()->after('offer_currency');
            $table->decimal('commission_fee', 10, 2)->default(0.00)->after('amount');
            $table->decimal('commission_fee_rate', 5, 2)->default(0.00)->after('commission_fee');
            $table->string('offer_service_type')->nullable()->after('commission_fee_rate');
            $table->string('product_id')->nullable()->after('replacement_qty');
            $table->string('offer_id')->nullable()->after('product_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('g2g_orders', function (Blueprint $table) {
            $table->dropColumn([
                'order_payment_status',
                'offer_currency',
                'checkout_currency',
                'commission_fee',
                'commission_fee_rate',
                'offer_service_type',
                'product_id',
                'offer_id',
            ]);
        });
    }
};
