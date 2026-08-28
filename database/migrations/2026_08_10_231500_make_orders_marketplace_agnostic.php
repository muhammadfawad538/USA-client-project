<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Orders stop being G2G's.
 *
 * The client asked whether the order system handles G2G, G2A and marketplaces yet
 * to come. It did not: the table was `g2g_orders`, the model was `G2GOrder`, and
 * adding G2A would have meant a second parallel order table — the same mistake as
 * the second product catalogue, and with the same consequence, that every screen
 * and report has to learn about both.
 *
 * `order_id` also loses its standalone uniqueness. It is the *marketplace's*
 * reference, unique only within that marketplace, so two marketplaces issuing the
 * same reference must be two orders. Uniqueness moves to the pair, which keeps the
 * idempotency guarantee that stops a retried webhook buying twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::rename('g2g_orders', 'marketplace_orders');

        Schema::table('marketplace_orders', function (Blueprint $table) {
            // Defaulted to g2g so the rows already in the table — all of them from
            // G2G, which was the only marketplace — stay correct without a backfill.
            $table->string('marketplace', 16)->default('g2g')->after('id')->index();
        });

        // The old single-column unique index has to go before the composite can
        // replace it, or an order id could never be reused across marketplaces.
        $this->dropOrderIdUnique();

        Schema::table('marketplace_orders', function (Blueprint $table) {
            $table->unique(['marketplace', 'order_id'], 'marketplace_orders_unique_reference');
        });
    }

    public function down(): void
    {
        Schema::table('marketplace_orders', function (Blueprint $table) {
            $table->dropUnique('marketplace_orders_unique_reference');
        });

        // Reversing is only safe while G2G is the only marketplace present. If rows
        // from another marketplace exist, the old unique index cannot be recreated
        // and this must not half-apply.
        $others = DB::table('marketplace_orders')->where('marketplace', '!=', 'g2g')->count();

        if ($others > 0) {
            throw new RuntimeException(
                "Cannot roll back: {$others} order(s) belong to a marketplace other than G2G. "
                .'Reverting would put them in a table named for G2G under a unique index they may violate.'
            );
        }

        Schema::table('marketplace_orders', function (Blueprint $table) {
            $table->dropIndex(['marketplace']);
            $table->dropColumn('marketplace');
            $table->unique('order_id');
        });

        Schema::rename('marketplace_orders', 'g2g_orders');
    }

    /**
     * Drop whatever unique index sits on order_id alone.
     *
     * Named rather than guessed because the index was created by an anonymous
     * `->unique()` in the original migration and by a different route in SQLite,
     * so the two environments do not agree on its name.
     */
    private function dropOrderIdUnique(): void
    {
        $indexes = collect(Schema::getIndexes('marketplace_orders'))
            ->filter(fn ($index) => $index['unique'] && $index['columns'] === ['order_id']);

        foreach ($indexes as $index) {
            Schema::table('marketplace_orders', function (Blueprint $table) use ($index) {
                $table->dropUnique($index['name']);
            });
        }
    }
};
