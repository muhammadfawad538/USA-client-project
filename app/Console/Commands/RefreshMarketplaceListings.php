<?php

namespace App\Console\Commands;

use App\Jobs\SyncProductToG2AJob;
use App\Jobs\SyncProductToG2GJob;
use App\Models\MarketplaceListing;
use App\Services\Pricing\PricingEngine;
use Illuminate\Console\Command;

/**
 * Push price and stock changes out to the marketplaces.
 *
 * The catalogue sync keeps supplier costs current and the pricing engine turns them
 * into a sell price, but nothing carried the result back to a live listing unless
 * somebody opened a product and pressed sync. So a listing kept advertising the price
 * it was created at, however far the supplier had moved underneath it.
 *
 * That drift costs money in both directions. A supplier price that rose leaves us
 * selling below cost — the order preflight catches that and holds the order, but only
 * after a customer has already paid and is waiting. A supplier price that fell leaves
 * us more expensive than we need to be, losing sales quietly.
 *
 * Only enabled listings are considered, and only ones that have actually moved, so
 * this stays cheap even against fifty thousand products: the work is proportional to
 * what we sell, not to what we hold.
 */
class RefreshMarketplaceListings extends Command
{
    protected $signature = 'listings:refresh
                            {--marketplace= : Only this marketplace}
                            {--limit=500 : Most listings to refresh in one run}
                            {--threshold=0.01 : Price move, in the listing currency, worth a push}
                            {--dry-run : Report the drift without pushing anything}';

    protected $description = 'Re-push listings whose price or stock has moved since they were listed';

    public function handle(PricingEngine $pricing): int
    {
        $dryRun    = (bool) $this->option('dry-run');
        $limit     = max(1, (int) $this->option('limit'));
        $threshold = max(0.0, (float) $this->option('threshold'));

        $listings = MarketplaceListing::query()
            ->enabled()
            ->where('status', '!=', MarketplaceListing::STATUS_PAUSED)
            ->when($this->option('marketplace'), fn ($q, $m) => $q->forMarketplace($m))
            ->with('product.supplierOffers')
            ->get();

        if ($listings->isEmpty()) {
            $this->info('No enabled listings to check.');

            return self::SUCCESS;
        }

        $drifted = 0;
        $pushed  = 0;
        $skipped = 0;

        foreach ($listings as $listing) {
            $product = $listing->product;

            if ($product === null) {
                $skipped++;
                continue;
            }

            $reason = $this->driftReason($listing, $product, $pricing, $threshold);

            if ($reason === null) {
                continue;
            }

            $drifted++;

            $this->line(sprintf('  %-42s %s', \Illuminate\Support\Str::limit($product->name, 40), $reason));

            if ($dryRun || $pushed >= $limit) {
                continue;
            }

            // Re-uses the same job the manual sync button does, so a refreshed listing
            // and a hand-pushed one cannot end up shaped differently.
            if ($listing->marketplace === MarketplaceListing::MARKETPLACE_G2G) {
                SyncProductToG2GJob::dispatch($product);
                $pushed++;
            } elseif ($listing->marketplace === MarketplaceListing::MARKETPLACE_G2A) {
                SyncProductToG2AJob::dispatch($product);
                $pushed++;
            } else {
                // Eneba has no push path yet. Counted rather than silently
                // ignored, so the number of stale listings is visible.
                $skipped++;
            }
        }

        $this->newLine();
        $this->info(sprintf(
            '%d listing(s) checked, %d drifted, %d queued for re-push.',
            $listings->count(),
            $drifted,
            $pushed
        ));

        if ($skipped > 0) {
            $this->warn($skipped.' drifted listing(s) had no push path and were left as they are.');
        }

        if ($drifted > $limit && ! $dryRun) {
            $this->warn(sprintf('Capped at %d this run. Re-run to continue.', $limit));
        }

        return self::SUCCESS;
    }

    /**
     * Why this listing no longer matches reality, or null if it does.
     *
     * Stock is checked before price on purpose: a product nothing supplies has no
     * price to compare, and reporting it as a price change would be misleading.
     */
    private function driftReason(
        MarketplaceListing $listing,
        $product,
        PricingEngine $pricing,
        float $threshold
    ): ?string {
        $hasSupply = $product->hasLiveSupply();

        if (! $hasSupply) {
            return $listing->status === MarketplaceListing::STATUS_LISTED
                ? 'no supplier stock, but still listed'
                : null;
        }

        if ($listing->listed_price === null) {
            return 'never pushed';
        }

        $result = $pricing->price($product, ['marketplace' => $listing->marketplace]);
        $moved  = abs($result->listPrice - (float) $listing->listed_price);

        if ($moved > $threshold) {
            return sprintf(
                'price %s → %s %s',
                number_format((float) $listing->listed_price, 2),
                number_format($result->listPrice, 2),
                strtoupper((string) ($result->listCurrency ?? $listing->listed_currency ?? ''))
            );
        }

        // The currency itself can move, which a price comparison alone would miss —
        // the retail currency switched to EUR on 21 Aug and every listing predating
        // that was still advertising its old one.
        $listedCurrency = strtoupper((string) $listing->listed_currency);
        $currentCurrency = strtoupper((string) ($result->listCurrency ?? ''));

        if ($listedCurrency !== '' && $currentCurrency !== '' && $listedCurrency !== $currentCurrency) {
            return sprintf('currency %s → %s', $listedCurrency, $currentCurrency);
        }

        return null;
    }
}
