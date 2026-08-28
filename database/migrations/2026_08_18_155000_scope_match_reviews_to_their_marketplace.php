<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A review belongs to one product on one marketplace.
 *
 * `product_id` carried a standalone unique index, so a product could only ever have
 * one review row. Mapping it on G2G would then have deleted or overwritten the fact
 * that it still needed work on G2A, and the queue would have quietly under-reported
 * how much was outstanding.
 *
 * Same correction as the overrides table beside it, and the orders table before
 * that: what identifies a row is the marketplace and the reference together.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->dropProductIdUnique();

        Schema::table('marketplace_match_reviews', function (Blueprint $table) {
            $table->unique(['marketplace', 'product_id'], 'marketplace_reviews_unique_product');
        });
    }

    public function down(): void
    {
        $duplicates = \DB::table('marketplace_match_reviews')
            ->select('product_id')
            ->groupBy('product_id')
            ->havingRaw('COUNT(*) > 1')
            ->count();

        if ($duplicates > 0) {
            throw new RuntimeException(
                "Cannot roll back: {$duplicates} product(s) are under review on more than one marketplace. "
                .'Restoring the old constraint would have to discard all but one.'
            );
        }

        Schema::table('marketplace_match_reviews', function (Blueprint $table) {
            $table->dropUnique('marketplace_reviews_unique_product');
            $table->unique('product_id');
        });
    }

    /**
     * MySQL will not drop an index a foreign key depends on, so that comes off
     * first. SQLite rebuilds the table wholesale and cannot drop a foreign key by
     * name at all, so it is left alone there.
     */
    private function dropProductIdUnique(): void
    {
        $isSqlite = \DB::connection()->getDriverName() === 'sqlite';

        $foreignKeys = $isSqlite
            ? collect()
            : collect(Schema::getForeignKeys('marketplace_match_reviews'))
                ->filter(fn ($f) => $f['columns'] === ['product_id']);

        foreach ($foreignKeys as $foreign) {
            Schema::table('marketplace_match_reviews', function (Blueprint $table) use ($foreign) {
                $table->dropForeign($foreign['name']);
            });
        }

        foreach (collect(Schema::getIndexes('marketplace_match_reviews'))
            ->filter(fn ($i) => $i['unique'] && $i['columns'] === ['product_id']) as $index) {
            Schema::table('marketplace_match_reviews', function (Blueprint $table) use ($index) {
                $table->dropUnique($index['name']);
            });
        }

        if ($foreignKeys->isNotEmpty()) {
            Schema::table('marketplace_match_reviews', function (Blueprint $table) {
                $table->foreign('product_id')->references('id')->on('products')->cascadeOnDelete();
            });
        }
    }
};
