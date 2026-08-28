<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Invoices — plan Phase 2a Step 7, extended per the client's 6 Aug requirements.
 *
 * Three kinds are recorded:
 *
 *   supplier_purchase  stock bought from a supplier
 *   wallet_topup       funds added to a supplier wallet
 *   consumer           a sale to a buyer
 *
 * Every invoice carries an NZD figure for New Zealand tax reporting, alongside the
 * original currency it was actually transacted in.
 *
 * The FX columns exist because a tax figure has to be defensible. The rate is
 * captured at the moment of the transaction and stored on the row, together with
 * the source it came from (RBNZ, XE) and when that rate was published. Converting
 * later at today's rate would make historical totals drift every time a report is
 * run, and there would be no way to show an auditor where a number came from.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('invoices', function (Blueprint $table) {
            $table->id();

            // supplier_purchase | wallet_topup | consumer
            $table->string('type', 24);
            // Who it came from or went to: relograde, reloadly, g2g, g2a ...
            $table->string('source', 32);

            // The issuer's own reference, where they give one.
            $table->string('external_id', 191)->nullable();
            // Our reference for the originating order, where there is one.
            $table->string('order_reference', 191)->nullable();

            $table->timestamp('issued_at');

            // As transacted.
            $table->decimal('amount', 14, 4);
            $table->string('currency', 10);

            // Converted for tax reporting. Null when no rate was available — never
            // guessed, because a made-up number in a tax report is worse than a gap.
            $table->decimal('amount_nzd', 14, 4)->nullable();
            $table->decimal('fx_rate', 18, 8)->nullable();
            // Which approved source the rate came from, e.g. RBNZ.
            $table->string('fx_source', 32)->nullable();
            // When that rate was published, not when we ran the report.
            $table->timestamp('fx_rate_at')->nullable();

            // pending | downloaded | generated | failed
            $table->string('status', 16)->default('pending');
            // Where the document lives once fetched or produced.
            $table->string('file_path', 255)->nullable();
            $table->string('download_url', 512)->nullable();

            $table->json('meta')->nullable();
            $table->timestamps();

            // An issuer's reference is unique to that issuer.
            $table->unique(['source', 'external_id']);
            $table->index(['type', 'issued_at']);
            $table->index('order_reference');
            $table->index('status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('invoices');
    }
};
