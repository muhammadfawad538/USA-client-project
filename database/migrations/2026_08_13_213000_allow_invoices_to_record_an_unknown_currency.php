<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An invoice may not know what currency it is in.
 *
 * The rule everywhere else is that an unstated currency stays unstated rather than
 * being replaced with a plausible default — see the order currency work. The
 * invoices table could not express that: `currency` was NOT NULL, so the only ways
 * to record such an invoice were to invent a currency or to drop the row.
 *
 * Both are wrong. Inventing one converts at the wrong rate and misstates income,
 * which is the defect the client reported. Dropping the row hides money that
 * actually moved. So the column becomes nullable, and an invoice with no currency is
 * recorded with no NZD figure — flagged, and left out of the totals until a human
 * resolves it, exactly like one whose currency has no published rate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->string('currency', 3)->nullable()->change();
        });
    }

    public function down(): void
    {
        // Rows with no currency cannot satisfy a NOT NULL column, and there is no
        // correct value to backfill them with. Reverting has to be a deliberate act
        // with a decision about those rows, not a silent default.
        $unknown = \DB::table('invoices')->whereNull('currency')->count();

        if ($unknown > 0) {
            throw new RuntimeException(
                "Cannot roll back: {$unknown} invoice(s) have no stated currency. "
                .'Resolve or delete them first — there is no safe value to assume.'
            );
        }

        Schema::table('invoices', function (Blueprint $table) {
            $table->string('currency', 3)->nullable(false)->change();
        });
    }
};
