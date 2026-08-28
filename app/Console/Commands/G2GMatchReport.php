<?php

namespace App\Console\Commands;

use App\Models\G2GProduct;
use App\Models\Product;
use App\Services\G2GProductMatcher;
use Illuminate\Console\Command;

/**
 * Reports how much of our catalogue matches a G2G product automatically.
 *
 * Written because "is the matching problem actually fixed" was being answered from
 * memory. It runs entirely against the imported G2G catalogue and makes no API
 * calls, so it can be re-run any time the figure is questioned.
 *
 * Candidates come from the same brand, which is how the sync narrows them before
 * scoring. A product whose brand has no G2G equivalent is counted separately from
 * one that has candidates but no confident match — the two need different fixes.
 */
class G2GMatchReport extends Command
{
    protected $signature = 'g2g:match-report {--show-unmatched=0 : List this many unmatched products}';

    protected $description = 'Report automatic G2G matching accuracy across the catalogue';

    public function handle(G2GProductMatcher $matcher): int
    {
        $g2gProducts = G2GProduct::query()->get(['product_id', 'product_name', 'brand_name', 'region_name']);

        if ($g2gProducts->isEmpty()) {
            $this->error('No G2G products imported, so there is nothing to match against. Run g2g:sync-products first.');

            return self::FAILURE;
        }

        // Grouped once. Scoring every one of our products against the entire G2G
        // catalogue would be the same brute force the sync used to do.
        $byBrand = $g2gProducts->groupBy(fn ($p) => $this->normalise((string) $p->brand_name));

        $counts = ['confident' => 0, 'review' => 0, 'no_candidates' => 0];
        $unmatched = [];

        $products = Product::query()->get(['id', 'name', 'brand_slug', 'category', 'price_currency', 'face_value_amount']);

        foreach ($products as $product) {
            $candidates = $byBrand->get($this->normalise((string) $product->brand_slug), collect());

            if ($candidates->isEmpty()) {
                $counts['no_candidates']++;
                $unmatched[] = [$product->name, 'no G2G product for this brand'];

                continue;
            }

            $result = $matcher->match($product, $candidates->map(fn ($c) => [
                'product_id'   => $c->product_id,
                'product_name' => $c->product_name,
                'region_name'  => $c->region_name,
            ])->all());

            if ($result['confident']) {
                $counts['confident']++;

                continue;
            }

            $counts['review']++;
            $unmatched[] = [$product->name, $result['reason']];
        }

        $total = max(1, $products->count());
        $pct = fn (int $n) => round($n / $total * 100, 1).'%';

        $this->table(
            ['Outcome', 'Products', 'Share'],
            [
                ['Matched automatically', $counts['confident'], $pct($counts['confident'])],
                ['Needs manual review', $counts['review'], $pct($counts['review'])],
                ['No G2G product for the brand', $counts['no_candidates'], $pct($counts['no_candidates'])],
                ['Total', $products->count(), '100%'],
            ]
        );

        /*
         * The figure that actually answers "is matching accurate".
         *
         * Products whose brand has no G2G equivalent at all say nothing about the
         * matcher — they are a gap in what has been imported, or a brand G2G does
         * not carry. Mixing them into the headline makes the matcher look far worse
         * than it is, and hides whether the original mismatch problem is fixed.
         */
        $withCandidates = $counts['confident'] + $counts['review'];

        if ($withCandidates > 0) {
            $this->newLine();
            $this->info(sprintf(
                'Of the %d products that have a G2G counterpart, %.1f%% match automatically and %.1f%% go to review.',
                $withCandidates,
                $counts['confident'] / $withCandidates * 100,
                $counts['review'] / $withCandidates * 100
            ));
        }

        $this->line(sprintf(
            'Measured against %d imported G2G products across %d brands.',
            $g2gProducts->count(),
            $byBrand->count()
        ));

        /*
         * "No counterpart" is a coverage figure, not a matching one.
         *
         * It stayed flat when the import went from 674 brands to the full 3,068, so
         * it is not a gap in what we have pulled: G2G genuinely does not carry those
         * brands. Aircash and Netflix are the clearest cases, dozens of products on
         * our side and nothing at all on theirs. That is a reason to add more
         * marketplaces, not a defect in the matcher, and reading it as a matching
         * failure would send someone to fix the wrong thing.
         */
        if ($counts['no_candidates'] > 0) {
            $this->newLine();
            $this->warn(sprintf(
                '%s of the catalogue has no G2G counterpart at all. That is marketplace coverage, not matching accuracy.',
                $pct($counts['no_candidates'])
            ));
        }

        if ($show = (int) $this->option('show-unmatched')) {
            $this->newLine();
            $this->table(['Product', 'Why not matched'], array_slice($unmatched, 0, $show));
        }

        return self::SUCCESS;
    }

    /** Brand names arrive spelled differently on each side; compare them loosely. */
    private function normalise(string $value): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower($value)) ?? '';
    }
}
