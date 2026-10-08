<?php

namespace App\Jobs;

use App\Events\SingleProductSyncEvent;
use App\Models\G2AProduct;
use App\Models\MarketplaceListing;
use App\Models\MarketplaceMatchReview;
use App\Models\MarketplaceOrder;
use App\Models\MarketplaceProductOverride;
use App\Models\Product;
use App\Models\SyncLog;
use App\Services\Marketplaces\Connectors\G2AMarketplace;
use App\Services\Marketplaces\Matching\G2AProductMatcher;
use App\Services\Pricing\PricingEngine;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Log;

/**
 * Push one product's price and stock to G2A as a dropshipping offer.
 *
 * A product_id override (MarketplaceProductOverride, match_method =
 * product_id) is always honoured as-is -- an operator decision always wins
 * and is never re-scored. Otherwise this now matches automatically against
 * the locally-cached G2A catalogue (g2a_products, kept current by
 * ProcessG2AProductsSync) via G2AProductMatcher: a confident match is used
 * directly; anything else (ambiguous, no candidates, no catalogue at all)
 * fails closed to Manual Review rather than guessing. A 'search'-method
 * override's own search text is still surfaced in that review's reason when
 * the catalogue is empty, but no longer blocks automatic matching once real
 * candidates exist -- G2AProductMatcher's own clean-room validation (run
 * against the real synced sandbox catalogue) is what proved this safe to
 * wire in.
 *
 * Sync state is recorded on the product's own MarketplaceListing row --
 * external_offer_id, external_product_id, listed_price, listed_currency,
 * last_pushed_at, last_error -- the same columns RefreshMarketplaceListings
 * already reads to detect drift and decide whether a listing needs re-pushing
 * (see its own driftReason()). This job is also what RefreshMarketplaceListings
 * is meant to dispatch for a drifted G2A listing, closing the "G2A ... has no
 * push path yet" gap noted in that command's own comment.
 *
 * The G2A order/webhook/fulfilment side is explicitly out of scope here too --
 * this job only keeps an existing offer's price and stock current.
 */
class SyncProductToG2AJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Which marketplace this job lists to. Everything it records is keyed by it. */
    private const MARKETPLACE = MarketplaceOrder::MARKETPLACE_G2A;

    public int $tries = 3;
    public int $backoff = 30;

    /**
     * Same reasoning as SyncProductToG2GJob's own retryUntil(): a throttle
     * release burns an attempt, so a three-attempt cap would fail a perfectly
     * good product that merely arrived during a busy minute.
     */
    public function retryUntil(): \DateTimeInterface
    {
        return now()->addHours(2);
    }

    protected Product $product;

    public function __construct(Product $product)
    {
        // A manual, single-product push -- mirrors G2G's own 'g2g-priority'
        // queue, kept separate so a G2A run never waits behind a G2G one or
        // vice versa.
        $this->onQueue('g2a-priority');

        $this->product = $product;
    }

    public function handle(G2AMarketplace $g2a): void
    {
        // Pre-orders are the storefront's, not a marketplace's -- same reasoning
        // as SyncProductToG2GJob: the buyer here expects a key immediately.
        if ($this->product->is_preorder) {
            Log::info(sprintf('[G2A SYNC] "%s" is a pre-order and is not listed on marketplaces.', $this->product->name));

            return;
        }

        // Listing on G2A is per product and per marketplace, never implied --
        // same requirement SyncProductToG2GJob already honours for G2G. G2A
        // charges for every offer created, so nothing here runs unless this
        // specific product was deliberately enabled for G2A. The row itself
        // (not just the boolean MarketplaceListing::allows() returns) is kept,
        // since it is also where this run's result gets recorded.
        $listing = MarketplaceListing::where('product_id', $this->product->id)
            ->forMarketplace(self::MARKETPLACE)
            ->enabled()
            ->where('status', '!=', MarketplaceListing::STATUS_PAUSED)
            ->first();

        if (! $listing) {
            Log::info(sprintf('[G2A SYNC] "%s" is not enabled for G2A listing.', $this->product->name));

            return;
        }

        event(new SingleProductSyncEvent($this->product->id, 'running', 'Initializing G2A sync...'));

        $syncLog = SyncLog::create([
            'provider'   => 'g2a',
            'type'       => 'export',
            'entity'     => 'single_product_sync',
            'status'     => 'running',
            'started_at' => now(),
            'payload'    => ['product_id' => $this->product->id, 'product_name' => $this->product->name],
        ]);

        $product = $this->product;

        try {
            $override = MarketplaceProductOverride::forMarketplace(self::MARKETPLACE)
                ->where('product_id', $product->id)
                ->first();

            $resolved = $this->resolveG2AProduct($product, $override);

            if ($resolved['product_id'] === null) {
                $reason = $resolved['reason'];

                Log::info(sprintf('[G2A SYNC] "%s": %s', $product->name, $reason));

                $listing->update(['last_error' => Str::limit($reason, 250)]);

                $syncLog->update([
                    'status'       => 'skipped',
                    'completed_at' => now(),
                    'message'      => $reason,
                ]);

                event(new SingleProductSyncEvent($product->id, 'warning', $reason));

                return;
            }

            $g2aProductId = $resolved['product_id'];

            // Stock is checked before price, same ordering and reasoning as
            // RefreshMarketplaceListings::driftReason(): a product nothing
            // supplies has no meaningful price to compute at all (cost falls
            // through to 0, which pricing correctly refuses to list).
            $bestOffer = $product->bestOffer();
            $stockQty  = match (true) {
                $bestOffer === null                => 0,
                $bestOffer->stock_quantity !== null => max(0, $bestOffer->stock_quantity),
                default                             => 100,
            };

            // G2A's own variant() builder floors quantity at 1 -- it has no way
            // to state "zero stock" through the inventory size field at all, so
            // availability is carried entirely by `active` instead.
            if ($stockQty < 1 && empty($listing->external_offer_id)) {
                $reason = 'Out of stock everywhere and never listed on G2A before -- skipped rather than paying to create an offer with nothing to sell.';

                Log::info(sprintf('[G2A SYNC] "%s": %s', $product->name, $reason));

                $listing->update(['last_error' => Str::limit($reason, 250)]);

                $syncLog->update([
                    'status'       => 'skipped',
                    'completed_at' => now(),
                    'message'      => $reason,
                ]);

                event(new SingleProductSyncEvent($product->id, 'warning', $reason));

                return;
            }

            // Already listed but now out of stock: there is no live supplier
            // cost to price from, so the last confirmed listed price is reused
            // to mark the offer inactive rather than recomputed from a cost
            // that would fall through to 0 and be refused by pricing.
            if ($stockQty < 1) {
                $finalPrice = (float) $listing->listed_price;
                $currency   = (string) ($listing->listed_currency ?: 'EUR');
            } else {
                $pricing    = $this->calculatePricing($product);
                $finalPrice = $pricing['final_price'];
                $currency   = $pricing['currency'];
            }

            $offerPayload = [
                'product_id' => $g2aProductId,
                'price'      => $finalPrice,
                'quantity'   => $stockQty,
                'active'     => $stockQty > 0,
            ];

            $result = $listing->external_offer_id
                ? $g2a->updateOffer($listing->external_offer_id, $offerPayload)
                : $g2a->createOffer($offerPayload);

            if (! $result['success']) {
                throw new \Exception($result['error'] ?? 'G2A rejected the offer.');
            }

            $offerId = $result['offer_id'] ?? $listing->external_offer_id;

            $listing->update([
                'external_offer_id'   => $offerId,
                'external_product_id' => $g2aProductId,
                'listed_price'        => $finalPrice,
                'listed_currency'     => strtoupper($currency),
                'last_pushed_at'      => now(),
                'status'              => MarketplaceListing::STATUS_LISTED,
                'last_error'          => null,
            ]);

            $syncLog->update([
                'status'       => 'success',
                'completed_at' => now(),
                'message'      => "G2A offer synced. Offer ID: {$offerId}",
            ]);

            event(new SingleProductSyncEvent($product->id, 'success', "{$product->name} G2A sync completed successfully!", [
                'g2a_final_price' => number_format($finalPrice, 2, '.', ''),
                'g2a_offer_id'    => (string) $offerId,
            ]));
        } catch (\Throwable $e) {
            // The live-write guard and a refused-credentials auth failure both
            // throw a plain RuntimeException -- neither is a code defect, both
            // are a deliberately- or correctly-blocked state, so both are
            // reported as skipped rather than failed, and the listing's own
            // status is left alone rather than being marked FAILED for a
            // deliberate safety block. Anything else (a real API rejection, a
            // pricing refusal) is a genuine failure.
            $blocked = $e instanceof \RuntimeException;

            Log::warning(sprintf(
                '[G2A SYNC] "%s" %s: %s',
                $product->name,
                $blocked ? 'was blocked' : 'failed',
                $e->getMessage()
            ));

            $listing->update(array_filter([
                'last_error' => Str::limit($e->getMessage(), 250),
                'status'     => $blocked ? null : MarketplaceListing::STATUS_FAILED,
            ], fn ($v) => $v !== null));

            $syncLog->update([
                'status'       => $blocked ? 'skipped' : 'failed',
                'completed_at' => now(),
                'message'      => Str::limit($e->getMessage(), 250),
            ]);

            event(new SingleProductSyncEvent($product->id, $blocked ? 'warning' : 'failed', $e->getMessage()));

            if (! $blocked) {
                $this->fail($e);
            }
        }
    }

    /**
     * Laravel's only hook for a job the queue itself gives up on -- see
     * SyncProductToG2GJob::failed()'s own docblock for why this exists at
     * all: without it, a product that exhausts its retries is left with no
     * SyncLog row and no trace anywhere.
     */
    public function failed(\Throwable $exception): void
    {
        SyncLog::create([
            'provider'     => 'g2a',
            'type'         => 'export',
            'entity'       => 'single_product_sync',
            'status'       => 'failed',
            'started_at'   => now(),
            'completed_at' => now(),
            'payload'      => ['product_id' => $this->product->id, 'product_name' => $this->product->name],
            'message'      => Str::limit($exception->getMessage(), 250),
        ]);
    }

    /**
     * Resolve the exact G2A product id to list this product against.
     *
     * A product_id override always wins outright -- an operator decision is
     * never re-scored. Otherwise the locally-cached G2A catalogue
     * (g2a_products) is matched automatically via G2AProductMatcher: a
     * confident match is used directly, same as a pinned override; anything
     * else (ambiguous, no confident candidate, or no catalogue at all) fails
     * closed, is queued to Match Review, and returns no product id so the
     * caller skips the push entirely.
     *
     * @return array{product_id: ?string, product_name: ?string, reason: ?string}
     */
    private function resolveG2AProduct(Product $product, ?MarketplaceProductOverride $override): array
    {
        $pinnedId = $this->pinnedG2AProductId($override);

        if ($pinnedId !== null) {
            // A pinned mapping is, by definition, correct -- an operator put
            // it there. Nothing further to resolve or review for it.
            MarketplaceMatchReview::forMarketplace(self::MARKETPLACE)
                ->where('product_id', $product->id)
                ->update(['status' => MarketplaceMatchReview::STATUS_RESOLVED]);

            return ['product_id' => $pinnedId, 'product_name' => $override->g2g_product_name, 'reason' => null];
        }

        $candidates = G2AProduct::all();
        $result = $candidates->isEmpty() ? null : app(G2AProductMatcher::class)->match($product, $candidates);

        if ($result && $result['confident'] && $result['product']) {
            Log::info(sprintf('[G2A MATCH] "%s": %s', $product->name, $result['reason']));

            MarketplaceMatchReview::forMarketplace(self::MARKETPLACE)
                ->where('product_id', $product->id)
                ->update(['status' => MarketplaceMatchReview::STATUS_RESOLVED]);

            return [
                'product_id'   => $result['product']['product_id'],
                'product_name' => $result['product']['name'],
                'reason'       => null,
            ];
        }

        $reason = $result ? $result['reason'] : $this->unresolvedReason($override);

        $this->queueMatchReview($product, $result, $reason, $candidates->count());

        return ['product_id' => null, 'product_name' => null, 'reason' => $reason];
    }

    /**
     * The exact G2A product id a product_id override pins, or null if none is pinned.
     *
     * The column is still named g2g_product_id/g2g_product_name (the table
     * started G2G-only and was generalised without a rename -- see the
     * model's own docblock) but holds whichever marketplace's id the
     * override's own `marketplace` column says.
     */
    private function pinnedG2AProductId(?MarketplaceProductOverride $override): ?string
    {
        if (! $override || $override->match_method !== MarketplaceProductOverride::METHOD_PRODUCT_ID) {
            return null;
        }

        $id = trim((string) $override->g2g_product_id);

        return $id !== '' ? $id : null;
    }

    /**
     * Only reached when the local G2A catalogue has nothing cached at all
     * (G2AProductMatcher never ran), so there is no matcher reason to surface
     * instead -- any candidate-backed outcome (ambiguous, no confident match)
     * always carries its own reason from the matcher itself.
     */
    private function unresolvedReason(?MarketplaceProductOverride $override): string
    {
        if (! $override) {
            return 'No G2A product mapping exists yet, and the local G2A catalogue is empty -- run ProcessG2AProductsSync to populate it, or pin a product id by hand.';
        }

        if ($override->match_method === MarketplaceProductOverride::METHOD_SEARCH) {
            return sprintf(
                'Mapped by search text ("%s"), but the local G2A catalogue is empty so automatic matching could not run -- run ProcessG2AProductsSync, or pin a product id by hand.',
                (string) $override->search_term
            );
        }

        return 'The G2A product mapping for this product is missing its product id, and the local G2A catalogue is empty so automatic matching could not run.';
    }

    private function queueMatchReview(Product $product, ?array $result, string $reason, int $candidateCount): void
    {
        $best = $result['product'] ?? null;

        MarketplaceMatchReview::updateOrCreate(
            ['marketplace' => self::MARKETPLACE, 'product_id' => $product->id],
            [
                'product_name'        => $product->name,
                'parsed_brand'        => $product->brand_slug,
                'best_score'          => $result['score'] ?? 0,
                'best_candidate_id'   => $best['product_id'] ?? null,
                'best_candidate_name' => $best['name'] ?? null,
                'runner_up_name'      => $result['runner_up']['name'] ?? null,
                'candidate_count'     => $candidateCount,
                'reason'              => $reason,
                'status'              => MarketplaceMatchReview::STATUS_PENDING,
            ]
        );
    }

    /**
     * Same shape as SyncProductToG2GJob::calculatePricing(), generalised: the
     * supplier context is read from the product's own cheapest live offer
     * (Product::bestOffer(), the same routing every other marketplace already
     * uses) rather than a hardcoded supplier name, since G2A has no reason to
     * assume Relograde specifically.
     *
     * @return array{final_price: float, currency: string}
     */
    private function calculatePricing(Product $product): array
    {
        $pricing = app(PricingEngine::class)->price($product, [
            'supplier_key' => $product->bestOffer()?->supplier_key,
            'marketplace'  => self::MARKETPLACE,
        ]);

        if (! $pricing->shouldList) {
            throw new \Exception(sprintf(
                'Pricing held "%s" back from listing: %s',
                $product->name,
                implode(' ', $pricing->notes)
            ));
        }

        return [
            'final_price' => $pricing->listPrice,
            'currency'    => $pricing->listCurrency,
        ];
    }
}
