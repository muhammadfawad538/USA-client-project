<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Models\SupplierProductOffer;
use App\Services\Suppliers\Contracts\SupplierConnector;
use App\Services\Suppliers\Data\SupplierProductData;
use App\Services\Suppliers\Exceptions\SupplierRateLimitException;
use App\Services\Suppliers\SupplierRegistry;
use Illuminate\Console\Command;

/**
 * Correct Zendit products still carrying a face value computed the old way.
 *
 * Commit 1320109 fixed ZenditConnector to prefer `sendBenefits` over `price` for
 * face value, but that only reaches products created *after* the fix —
 * face_value_amount/currency are written by SyncSupplierCatalogJob only inside
 * Product::firstOrCreate()'s create array, so an existing row keeps whatever
 * value it was first created with, however many times it re-syncs.
 *
 * A plain re-sync will not fix the backlog either, and can make it worse:
 * unified_key bakes the face value into a card's identity (Product::keyFor()),
 * so a row whose corrected value differs from what is stored computes a
 * *different* key on the next sync, and firstOrCreate() creates a second
 * product rather than updating the first — the old row is left stale, its
 * offer silently moved to the new one, and any G2GProductMapping or
 * MarketplaceListing pointing at the old row is orphaned.
 *
 * This corrects the existing row in place instead: same id, same relationships,
 * unified_key recomputed and only written when nothing else already holds it.
 */
class CorrectZenditFaceValuesCommand extends Command
{
    protected $signature = 'catalog:correct-zendit-face-values
        {--dry-run : Report what would change without writing}';

    protected $description = 'Correct existing Zendit products still carrying a face value computed from `price` instead of `sendBenefits`';

    public function handle(SupplierRegistry $registry): int
    {
        $dryRun = (bool) $this->option('dry-run');

        if (! $registry->has('zendit')) {
            $this->error('Zendit is not registered.');

            return self::FAILURE;
        }

        $connector = $registry->get('zendit');

        if (! $connector->isConfigured()) {
            $this->error('Zendit has no credentials configured.');

            return self::FAILURE;
        }

        $candidates = Product::query()
            ->where('is_edited', false)
            ->whereHas('supplierOffers', fn ($q) => $q->where('supplier_key', 'zendit'));

        $total     = $candidates->clone()->count();
        $corrected = 0;
        $unchanged = 0;
        $collided  = 0;
        $missing   = 0;
        $waits     = 0;
        $examples  = [];

        $this->info($total.' Zendit product(s) to check.');

        $bar = $this->output->createProgressBar($total);

        $candidates->with(['supplierOffers' => fn ($q) => $q->where('supplier_key', 'zendit')])
            ->chunkById(200, function ($products) use (
                $connector, $dryRun, &$corrected, &$unchanged, &$collided, &$missing, &$waits, &$examples, $bar
            ) {
                foreach ($products as $product) {
                    $bar->advance();

                    $offer = $product->supplierOffers->first();

                    if (! $offer) {
                        $missing++;

                        continue;
                    }

                    $fresh = $this->fetchLive($connector, $offer->supplier_sku, $waits);

                    if ($fresh === null || $fresh->faceValue === null) {
                        $missing++;

                        continue;
                    }

                    $currentAmount = $product->face_value_amount !== null
                        ? (float) $product->face_value_amount
                        : null;

                    $currentCurrency = $product->face_value_currency
                        ? strtoupper($product->face_value_currency)
                        : null;

                    $freshCurrency = $fresh->faceValueCurrency ? strtoupper($fresh->faceValueCurrency) : null;

                    if ($currentAmount === (float) $fresh->faceValue && $currentCurrency === $freshCurrency) {
                        $unchanged++;

                        continue;
                    }

                    $newKey = Product::keyFor(
                        $product->brand_slug ?: $product->brand_name ?: $product->name,
                        $product->region_code,
                        $product->platform,
                        $fresh->faceValue,
                        $fresh->faceValueCurrency
                    );

                    /*
                     * The corrected identity already belongs to a different row.
                     * Merging their offers/mappings/listings is a decision for a
                     * human, not something to resolve silently here — same rule
                     * CorrectProductRegionsCommand applies for the same reason.
                     */
                    if ($newKey !== $product->unified_key
                        && Product::where('unified_key', $newKey)->where('id', '!=', $product->id)->exists()) {
                        $collided++;

                        continue;
                    }

                    if (count($examples) < 5) {
                        $examples[] = sprintf(
                            '%s  ->  %s %s (was %s %s)',
                            substr($product->name, 0, 48),
                            number_format($fresh->faceValue, 2),
                            $freshCurrency,
                            $currentAmount !== null ? number_format($currentAmount, 2) : '—',
                            $currentCurrency ?: '—'
                        );
                    }

                    if (! $dryRun) {
                        $product->forceFill([
                            'face_value_amount'   => $fresh->faceValue,
                            'face_value_currency' => $fresh->faceValueCurrency,
                            'unified_key'         => $newKey,
                            'name'                => Product::withDenomination(
                                $product->name,
                                $fresh->faceValue,
                                $fresh->faceValueCurrency
                            ),
                        ])->save();
                    }

                    $corrected++;
                }
            });

        $bar->finish();
        $this->newLine(2);

        foreach ($examples as $example) {
            $this->line('  '.$example);
        }

        $this->newLine();
        $this->info(($dryRun ? 'Would correct ' : 'Corrected ').$corrected.' product(s).');
        $this->line('  unchanged: '.$unchanged);

        if ($collided > 0) {
            $this->warn($collided.' left alone: the corrected value collides with a product that already exists.');
        }

        if ($missing > 0) {
            $this->warn($missing.' skipped: no live Zendit offer found for the stored SKU.');
        }

        if ($waits > 0) {
            $this->line('  rate-limit pauses: '.$waits);
        }

        return self::SUCCESS;
    }

    /**
     * A single live lookup, waiting out Zendit's own rate limit rather than
     * abandoning the run.
     *
     * The connector's throttle (AbstractSupplierConnector::throttle()) raises
     * SupplierRateLimitException instead of ever calling the API over the
     * limit, so there is nothing here to bypass or raise — retry_after is
     * simply waited out, in the same php artisan process, at the same
     * product the loop was already on. Nothing about chunkById() is
     * restarted: this only blocks the current iteration.
     */
    private function fetchLive(SupplierConnector $connector, string $supplierSku, int &$waits): ?SupplierProductData
    {
        while (true) {
            try {
                return $connector->getProductById($supplierSku);
            } catch (SupplierRateLimitException $e) {
                $waits++;

                $this->warn(sprintf(
                    '  Rate limited — waiting %d second(s) before resuming at this product.',
                    $e->retryAfterSeconds
                ));

                $this->wait($e->retryAfterSeconds);
            }
        }
    }

    /** Isolated so a test can stand in for real time instead of actually sleeping. */
    protected function wait(int $seconds): void
    {
        sleep($seconds);
    }
}
