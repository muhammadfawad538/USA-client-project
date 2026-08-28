<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Wallet balances for every supplier, not just Relograde.
 *
 * The dashboard read `relograde_balances`, a table with no supplier column and
 * three hard-coded currencies, so it could only ever show one supplier's wallet.
 * With four connected and more coming, that is the wrong shape: a balance is a
 * figure per supplier per currency.
 *
 * Stored rather than fetched on page load. Five suppliers queried every time
 * somebody opens the dashboard would be slow, would burn rate limit that orders
 * need, and would make the page fail whenever a supplier was briefly down. The
 * hourly balance check writes here instead, and `checked_at` makes the age of each
 * figure visible rather than implied.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_balances', function (Blueprint $table) {
            $table->id();

            $table->string('supplier_key', 32);
            $table->string('currency', 3);
            $table->decimal('amount', 18, 4)->default(0);

            // Whether this figure came from a sandbox account. A test wallet showing
            // alongside live ones without saying so would misrepresent the money
            // actually available.
            $table->boolean('is_sandbox')->default(false);

            $table->timestamp('checked_at')->nullable();
            $table->timestamps();

            $table->unique(['supplier_key', 'currency'], 'supplier_balances_unique_wallet');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_balances');
    }
};
