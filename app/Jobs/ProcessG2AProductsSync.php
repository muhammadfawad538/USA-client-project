<?php

namespace App\Jobs;

use App\Models\G2AProduct;
use App\Services\Exceptions\ApiRateLimitException;
use App\Services\Marketplaces\Connectors\G2AMarketplace;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Cache G2A's own seller-facing product catalogue locally (GET /v1/products),
 * the G2A equivalent of ProcessG2GProductsSync -- modeled directly on its
 * pagination/cursor/throttle pattern.
 *
 * G2A's own catalogue has no brand/category scoping the way G2G's does (the
 * endpoint takes no service_id/brand_id at all -- confirmed from the live
 * sandbox probe and the documented filter list: page, id, minQty,
 * minPriceFrom, minPriceTo, includeOutOfStock, updatedAtFrom, updatedAtTo),
 * so unlike ProcessG2GProductsSync this is one single job walking the whole
 * catalogue, not one dispatched per brand.
 *
 * Automatic product matching is NOT implemented here -- this job only keeps
 * the local cache current. Nothing here selects a G2A product for any
 * DigVault product.
 */
class ProcessG2AProductsSync implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 2;

    public $backoff = 5;

    /**
     * How long a saved page cursor is trusted before a fresh dispatch is
     * treated as a new walk rather than a resume -- same reasoning as
     * ProcessG2GProductsSync's own CURSOR_TTL_HOURS.
     */
    private const CURSOR_TTL_HOURS = 3;

    private const CURSOR_CACHE_KEY = 'g2a-products-sync-page';

    /**
     * Same reasoning as ProcessG2GProductsSync's own retryUntil(): a
     * throttle release burns an attempt, so a two-try cap would fail a
     * perfectly good walk that merely met the shared per-minute budget.
     */
    public function retryUntil(): \DateTimeInterface
    {
        return now()->addHours(2);
    }

    protected ?string $updatedAtFrom;

    protected ?string $updatedAtTo;

    /**
     * Left null for a full catalogue walk (the initial sync, or a periodic
     * full reconciliation). Passed through verbatim to GET /v1/products
     * when set, for a scheduled incremental dispatch to narrow the walk --
     * nothing here invents what these parameters DO beyond passing them
     * through exactly as documented; their precise filtering semantics
     * (created vs. updated, price vs. stock) are not independently
     * confirmed, so this job makes no assumption about them beyond "G2A
     * accepts these as query parameters."
     */
    public function __construct(?string $updatedAtFrom = null, ?string $updatedAtTo = null)
    {
        $this->updatedAtFrom = $updatedAtFrom;
        $this->updatedAtTo = $updatedAtTo;
    }

    public function handle(G2AMarketplace $g2a): void
    {
        $page = (int) Cache::get(self::CURSOR_CACHE_KEY, 1);

        try {
            do {
                $filters = [
                    'page' => $page,
                    // Always included, not only for a first/full walk: a
                    // product temporarily out of stock on G2A's side must
                    // not silently disappear from our own cache, only from
                    // whatever a later matching/offer step decides to do
                    // with its qty.
                    'includeOutOfStock' => true,
                ];

                if ($this->updatedAtFrom !== null) {
                    $filters['updatedAtFrom'] = $this->updatedAtFrom;
                }

                if ($this->updatedAtTo !== null) {
                    $filters['updatedAtTo'] = $this->updatedAtTo;
                }

                $response = $g2a->products($filters);

                if (! isset($response['docs']) || ! is_array($response['docs'])) {
                    Log::error("[G2A PRODUCTS SYNC] Malformed or failed response on page {$page}; stopping this run without clearing the resume cursor.");

                    return;
                }

                $docs = $response['docs'];

                if (empty($docs)) {
                    break;
                }

                $upsertData = [];

                foreach ($docs as $doc) {
                    $productId = trim((string) ($doc['id'] ?? ''));

                    if ($productId === '') {
                        continue;
                    }

                    $upsertData[] = [
                        'product_id' => $productId,
                        'name'       => trim((string) ($doc['name'] ?? '')),
                        'region'     => trim((string) ($doc['region'] ?? '')) ?: null,
                        'platform'   => trim((string) ($doc['platform'] ?? '')) ?: null,
                        'publisher'  => trim((string) ($doc['publisher'] ?? '')) ?: null,
                        'qty'        => isset($doc['qty']) ? (int) $doc['qty'] : null,
                        'categories' => json_encode($doc['categories'] ?? []),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                }

                if (! empty($upsertData)) {
                    G2AProduct::upsert(
                        $upsertData,
                        ['product_id'],
                        ['name', 'region', 'platform', 'publisher', 'qty', 'categories', 'updated_at']
                    );
                }

                // Saved after this page's own upsert has already landed, so a
                // throttle on the *next* page resumes here rather than
                // repeating a page already written -- same reasoning as
                // ProcessG2GProductsSync's own cursor save.
                Cache::put(self::CURSOR_CACHE_KEY, $page + 1, now()->addHours(self::CURSOR_TTL_HOURS));

                $page++;

                usleep(200000);

            } while (count($docs) > 0);

            // The walk reached its own natural end (a short/empty page) --
            // nothing left to resume, so the next dispatch starts at page 1.
            Cache::forget(self::CURSOR_CACHE_KEY);

        } catch (ApiRateLimitException $e) {
            // Being throttled is back-pressure, not a failure -- see
            // ProcessG2GProductsSync's own identical branch. The page
            // cursor from the last successfully-written page is already
            // saved above, so the retried dispatch resumes rather than
            // re-walking from page 1.
            Log::info("[G2A PRODUCTS SYNC] Throttled on page {$page}; retrying in {$e->retryAfterSeconds}s.");

            $this->release($e->retryAfterSeconds);
        }
    }
}
