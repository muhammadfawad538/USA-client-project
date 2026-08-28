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
        Schema::table('g2g_product_mappings', function (Blueprint $table) {
            $table->string('face_value_currency', 10)->nullable()->after('supplier_cost');
            $table->decimal('face_value_amount', 12, 2)->nullable()->after('face_value_currency');
            $table->decimal('price_amount', 12, 2)->nullable()->after('face_value_amount');
            $table->decimal('price_amount_in_payment_currency', 12, 2)->nullable()->after('price_amount');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('g2g_product_mappings', function (Blueprint $table) {
            $table->dropColumn([
                'face_value_currency',
                'face_value_amount',
                'price_amount',
                'price_amount_in_payment_currency',
            ]);
        });
    }
};