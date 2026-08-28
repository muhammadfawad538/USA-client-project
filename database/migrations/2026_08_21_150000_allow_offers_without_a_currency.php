<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An offer may be recorded without a currency.
 *
 * The column was NOT NULL, so a supplier product that stated no currency could not
 * be written at all: the insert threw, the sync logged "could not be stored", and the
 * product vanished from the catalogue. Found in the staging logs against Relograde,
 * where a run of Google Play and IMVU products arrive with the field empty.
 *
 * Dropping them is the wrong answer to the same question the rest of the system
 * already answers correctly elsewhere: an unknown currency stays unknown. The offer
 * is kept so the product is visible and can be investigated, and paused so it is
 * never selected for a purchase that would have to guess what it costs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplier_product_offers', function (Blueprint $table) {
            $table->string('currency', 10)->nullable()->change();
        });
    }

    public function down(): void
    {
        // Anything with an unknown currency would fail the NOT NULL constraint on the
        // way back, so it is paused and given a placeholder rather than deleted. The
        // pause is what keeps a placeholder from being treated as a real price.
        \DB::table('supplier_product_offers')
            ->whereNull('currency')
            ->update([
                'currency'      => 'XXX',   // ISO 4217 for "no currency"
                'is_paused'     => true,
                'paused_reason' => 'The supplier did not state a currency.',
            ]);

        Schema::table('supplier_product_offers', function (Blueprint $table) {
            $table->string('currency', 10)->nullable(false)->change();
        });
    }
};
