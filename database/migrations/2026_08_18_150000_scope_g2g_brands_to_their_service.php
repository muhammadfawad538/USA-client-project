<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A G2G brand is unique within its service, not globally.
 *
 * `brand_id` carried a standalone unique index, so a brand offered under two
 * services could only ever exist once and the second sighting silently overwrote
 * the first. The import therefore lost rows every run without reporting anything,
 * which is part of why brands the client can see on G2G were missing from ours.
 *
 * Uniqueness moves to the pair. That is also what the import upserts on, so a
 * brand can now appear under Gift Cards and Top Up at the same time, as it does on
 * G2G itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->dropBrandIdUnique();

        Schema::table('g2g_brands', function (Blueprint $table) {
            $table->unique(['service_id', 'brand_id'], 'g2g_brands_service_brand_unique');
        });
    }

    public function down(): void
    {
        Schema::table('g2g_brands', function (Blueprint $table) {
            $table->dropUnique('g2g_brands_service_brand_unique');
        });

        // Recreating the old index is only safe while no brand_id repeats across
        // services. If any do, that is the situation this migration existed to
        // allow, and reversing has to be a deliberate decision about which to keep.
        $duplicates = \DB::table('g2g_brands')
            ->select('brand_id')
            ->groupBy('brand_id')
            ->havingRaw('COUNT(*) > 1')
            ->count();

        if ($duplicates > 0) {
            throw new RuntimeException(
                "Cannot roll back: {$duplicates} brand(s) appear under more than one service. "
                .'Decide which service each belongs to before restoring the old constraint.'
            );
        }

        Schema::table('g2g_brands', function (Blueprint $table) {
            $table->unique('brand_id');
        });
    }

    /**
     * Drop whichever index sits on brand_id alone.
     *
     * Named rather than guessed: the original migration created it anonymously, and
     * MySQL and SQLite do not agree on what to call it.
     */
    private function dropBrandIdUnique(): void
    {
        $indexes = collect(Schema::getIndexes('g2g_brands'))
            ->filter(fn ($index) => $index['unique'] && $index['columns'] === ['brand_id']);

        foreach ($indexes as $index) {
            Schema::table('g2g_brands', function (Blueprint $table) use ($index) {
                $table->dropUnique($index['name']);
            });
        }
    }
};
