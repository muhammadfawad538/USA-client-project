<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Manual mapping becomes a first-class, per-marketplace tool.
 *
 * Two things drove this.
 *
 * First, it was built for G2G alone — `g2g_match_reviews` and
 * `g2g_product_overrides` — so G2A and Eneba would have needed their own copies of
 * the whole thing, the same mistake the order tables made before they were
 * rebuilt. The marketplaces also match differently: G2G needs an exact product id,
 * while G2A and Eneba match on a text search, so the mapping has to record *how* it
 * was matched rather than assuming one method.
 *
 * Second, and more important: G2G's API will only list a thousand brands per
 * service, and brands past that point — Aircash, Paysafecard, Netflix — cannot be
 * reached by listing at all. G2G also abbreviates, NFLX for Netflix, which no
 * name-scoring approach maps reliably. Manual mapping is therefore the primary way
 * products reach G2G, not a fallback for when the matcher fails, and an operator
 * needs to pin the attributes that decide the listing rather than only the product.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Each step checks first. The index swap at the end depends on dropping a
        // foreign key, which failed the first time this ran and left the earlier
        // steps applied — so re-running has to pick up where it stopped rather than
        // fall over on work already done.
        if (Schema::hasTable('g2g_match_reviews')) {
            Schema::rename('g2g_match_reviews', 'marketplace_match_reviews');
        }

        if (Schema::hasTable('g2g_product_overrides')) {
            Schema::rename('g2g_product_overrides', 'marketplace_product_overrides');
        }

        if (! Schema::hasColumn('marketplace_match_reviews', 'marketplace')) {
            Schema::table('marketplace_match_reviews', function (Blueprint $table) {
                $table->string('marketplace', 16)->default('g2g')->after('id')->index();
            });
        }

        if (! Schema::hasColumn('marketplace_product_overrides', 'marketplace')) {
            $this->addOverrideColumns();
        }

        $this->replaceProductUnique();
    }

    private function addOverrideColumns(): void
    {
        Schema::table('marketplace_product_overrides', function (Blueprint $table) {
            $table->string('marketplace', 16)->default('g2g')->after('id')->index();

            /*
             * The attributes an operator can pin by hand.
             *
             * Left null means "take whatever the match resolved". Set means the
             * operator has decided, and nothing may overwrite it — which is the
             * point, because the reason someone is on this screen is that the
             * automatic answer was wrong.
             */
            $table->string('locked_category', 191)->nullable()->after('g2g_product_name');
            $table->string('locked_region', 32)->nullable()->after('locked_category');
            $table->string('locked_platform', 64)->nullable()->after('locked_region');
            $table->decimal('locked_value', 12, 2)->nullable()->after('locked_platform');
            $table->string('locked_value_currency', 3)->nullable()->after('locked_value');

            /*
             * How this mapping was made. G2G pins an exact product id; G2A and Eneba
             * match on a search string. Recording it means one screen can serve all
             * three without pretending they work the same way.
             */
            $table->string('match_method', 16)->default('product_id')->after('locked_value_currency');
            $table->string('search_term', 191)->nullable()->after('match_method');
        });
    }

    public function down(): void
    {
        Schema::table('marketplace_product_overrides', function (Blueprint $table) {
            $table->dropUnique('marketplace_overrides_unique_product');
            $table->dropIndex(['marketplace']);
            $table->dropColumn([
                'marketplace', 'locked_category', 'locked_region', 'locked_platform',
                'locked_value', 'locked_value_currency', 'match_method', 'search_term',
            ]);
            $table->unique('product_id');
        });

        Schema::table('marketplace_match_reviews', function (Blueprint $table) {
            $table->dropIndex(['marketplace']);
            $table->dropColumn('marketplace');
        });

        Schema::rename('marketplace_product_overrides', 'g2g_product_overrides');
        Schema::rename('marketplace_match_reviews', 'g2g_match_reviews');
    }

    /**
     * Swap the single-column unique for the marketplace-scoped one.
     *
     * The foreign key on product_id has to come off first: MySQL will not drop an
     * index another constraint depends on, and the error it gives says nothing about
     * the foreign key being the reason. It is put back afterwards, pointing at the
     * composite index instead.
     */
    private function replaceProductUnique(): void
    {
        $alreadyDone = collect(Schema::getIndexes('marketplace_product_overrides'))
            ->contains(fn ($i) => $i['columns'] === ['marketplace', 'product_id']);

        if ($alreadyDone) {
            return;
        }

        /*
         * Only MySQL needs the foreign key taken off first, because it refuses to
         * drop an index another constraint depends on. SQLite rebuilds the whole
         * table for a schema change and has no such objection — and cannot drop a
         * foreign key by name at all, so attempting it there fails outright.
         */
        $needsForeignKeyDance = \DB::connection()->getDriverName() !== 'sqlite';

        $foreignKeys = $needsForeignKeyDance
            ? collect(Schema::getForeignKeys('marketplace_product_overrides'))
                ->filter(fn ($f) => $f['columns'] === ['product_id'])
            : collect();

        foreach ($foreignKeys as $foreign) {
            Schema::table('marketplace_product_overrides', function (Blueprint $table) use ($foreign) {
                $table->dropForeign($foreign['name']);
            });
        }

        foreach (collect(Schema::getIndexes('marketplace_product_overrides'))
            ->filter(fn ($i) => $i['unique'] && $i['columns'] === ['product_id']) as $index) {
            Schema::table('marketplace_product_overrides', function (Blueprint $table) use ($index) {
                $table->dropUnique($index['name']);
            });
        }

        Schema::table('marketplace_product_overrides', function (Blueprint $table) {
            $table->unique(['marketplace', 'product_id'], 'marketplace_overrides_unique_product');
        });

        if ($foreignKeys->isNotEmpty()) {
            Schema::table('marketplace_product_overrides', function (Blueprint $table) {
                $table->foreign('product_id')->references('id')->on('products')->cascadeOnDelete();
            });
        }
    }
};
