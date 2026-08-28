<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Offers stop being G2G's, the same way orders did.
 *
 * The client asked on 20 Aug for one central place showing active offers across
 * every marketplace rather than a screen filed under G2G. The table was
 * `g2g_offers` with no marketplace column, so G2A and Eneba would each have needed
 * their own copy — the mistake the order tables made before they were rebuilt.
 *
 * Renaming and adding the column now means the screen is already correct when those
 * connectors land, rather than needing a second migration and a second screen.
 *
 * Uniqueness moves to the pair for the same reason as orders: an offer id is unique
 * within the marketplace that issued it, not across them.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('g2g_offers')) {
            Schema::rename('g2g_offers', 'marketplace_offers');
        }

        if (! Schema::hasColumn('marketplace_offers', 'marketplace')) {
            Schema::table('marketplace_offers', function (Blueprint $table) {
                // Defaulted to g2g so existing rows, all of which came from G2G,
                // stay correct without a backfill.
                $table->string('marketplace', 16)->default('g2g')->after('id')->index();
            });
        }

        $this->replaceOfferUnique();
    }

    public function down(): void
    {
        $others = \DB::table('marketplace_offers')->where('marketplace', '!=', 'g2g')->count();

        if ($others > 0) {
            throw new RuntimeException(
                "Cannot roll back: {$others} offer(s) belong to a marketplace other than G2G. "
                .'Reverting would file them under a table named for G2G.'
            );
        }

        Schema::table('marketplace_offers', function (Blueprint $table) {
            $table->dropUnique('marketplace_offers_unique_reference');
            $table->dropIndex(['marketplace']);
            $table->dropColumn('marketplace');
            $table->unique('offer_id');
        });

        Schema::rename('marketplace_offers', 'g2g_offers');
    }

    private function replaceOfferUnique(): void
    {
        $alreadyDone = collect(Schema::getIndexes('marketplace_offers'))
            ->contains(fn ($i) => $i['columns'] === ['marketplace', 'offer_id']);

        if ($alreadyDone) {
            return;
        }

        foreach (collect(Schema::getIndexes('marketplace_offers'))
            ->filter(fn ($i) => $i['unique'] && $i['columns'] === ['offer_id']) as $index) {
            Schema::table('marketplace_offers', function (Blueprint $table) use ($index) {
                $table->dropUnique($index['name']);
            });
        }

        Schema::table('marketplace_offers', function (Blueprint $table) {
            $table->unique(['marketplace', 'offer_id'], 'marketplace_offers_unique_reference');
        });
    }
};
