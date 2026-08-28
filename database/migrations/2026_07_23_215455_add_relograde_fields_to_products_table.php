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
        Schema::table('products', function (Blueprint $table) {
            $table->string('face_value_currency')->nullable()->after('is_selectable_value');
            $table->decimal('face_value_amount', 12, 4)->nullable()->after('face_value_currency');
            $table->decimal('face_value_min', 12, 4)->nullable()->after('face_value_amount');
            $table->decimal('face_value_max', 12, 4)->nullable()->after('face_value_min');
            $table->decimal('face_value_min_in_payment_currency', 12, 4)->nullable()->after('face_value_max');
            $table->decimal('face_value_max_in_payment_currency', 12, 4)->nullable()->after('face_value_min_in_payment_currency');

            $table->decimal('price_amount', 12, 4)->nullable()->after('face_value_max_in_payment_currency');
            $table->decimal('price_amount_in_payment_currency', 12, 4)->nullable()->after('price_amount');
            $table->string('payment_currency')->nullable()->after('price_amount_in_payment_currency');

            $table->decimal('price_incl_vat', 12, 4)->nullable()->after('payment_currency');
            $table->decimal('price_incl_vat_in_payment_currency', 12, 4)->nullable()->after('price_incl_vat');
            $table->decimal('vat_amount', 12, 4)->nullable()->after('price_incl_vat_in_payment_currency');
            $table->decimal('vat_amount_in_payment_currency', 12, 4)->nullable()->after('vat_amount');
            $table->string('vat_category')->nullable()->after('vat_amount_in_payment_currency');

            $table->decimal('fee_variable', 12, 4)->nullable()->after('vat_category');
            $table->decimal('fee_fixed', 12, 4)->nullable()->after('fee_variable');
            $table->string('fee_currency')->nullable()->after('fee_fixed');
            $table->string('redeem_value')->nullable()->after('fee_currency');

            $table->boolean('is_stocked')->default(false)->after('redeem_value');
            $table->boolean('is_variable_product')->default(false)->after('is_stocked');
            $table->boolean('in_scope')->default(true)->after('is_variable_product');

            $table->boolean('is_g2g')->default(0)->after('is_uploaded');
            $table->text('g2g_product_id')->nullable()->after('is_g2g');

        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn([
                'face_value_currency',
                'face_value_amount',
                'face_value_min',
                'face_value_max',
                'face_value_min_in_payment_currency',
                'face_value_max_in_payment_currency',
                'price_amount',
                'price_amount_in_payment_currency',
                'payment_currency',
                'price_incl_vat',
                'price_incl_vat_in_payment_currency',
                'vat_amount',
                'vat_amount_in_payment_currency',
                'vat_category',
                'fee_variable',
                'fee_fixed',
                'fee_currency',
                'redeem_value',
                'is_stocked',
                'is_variable_product',
                'in_scope',
                'is_g2g',
                'g2g_product_id'
            ]);
        });
    }
};