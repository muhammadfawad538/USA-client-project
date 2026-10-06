<?php

namespace App\Jobs;

use App\Models\G2GBrand;
use App\Models\G2GProduct;
use App\Services\Exceptions\ApiRateLimitException;
use App\Services\G2GService;
use Exception;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class ProcessG2GProductsSync implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 2;

    public $backoff = 5;

    /**
     * How long a saved pagination cursor is trusted before a fresh dispatch for
     * the same service/brand/category is treated as a brand new walk rather than
     * a resume.
     *
     * Longer than retryUntil()'s own 2-hour window, so a cursor a throttled
     * retry is still legitimately going to use never expires out from under it
     * mid-wait. Short enough that a job abandoned for good (tries exhausted, or
     * simply never retried) does not have tomorrow's fresh scheduled dispatch
     * quietly resume from a day-old cursor instead of walking from the start.
     */
    private const CURSOR_TTL_HOURS = 3;

    /**
     * A throttled job is released back to the queue, and a release burns an attempt.
     *
     * With only two attempts a job that meets the per-minute ceiling twice would be
     * failed for good, so heavy runs would still lose most of the catalogue — just
     * more slowly than when the refusal was swallowed. A deadline instead of a
     * count lets it wait out the throttle as often as needed while still refusing to
     * retry forever on something genuinely broken.
     */
    public function retryUntil(): \DateTimeInterface
    {
        return now()->addHours(2);
    }

    protected string $serviceId;

    protected string $brandId;

    protected string $brandName;

    protected ?string $categoryId = null;

    /**
     * $brandId/$brandName may be blank -- that's what a category-based discovery
     * dispatch looks like (walking a category rather than a specific brand's own
     * listing), and every product's own brand is read off the API response
     * per row instead (see handle()). A brand-based dispatch still passes both,
     * exactly as before this constructor also had to support the other shape.
     */
    public function __construct(string $serviceId, string $brandId, string $brandName, ?string $categoryId = null)
    {
        $this->serviceId = trim($serviceId);
        $this->brandId = trim($brandId);
        $this->brandName = trim($brandName);
        $this->categoryId = $categoryId ? trim($categoryId) : null;
    }

    /**
     * Whether this dispatch has no brand at all -- a category-only discovery
     * walk rather than a specific brand's own listing. Checked through trim()
     * rather than a bare === '' so this holds regardless of how the blank
     * arrived (an empty string, or a value that is only whitespace) -- the
     * constructor already normalizes $brandId this same way, so this is a
     * defensive restatement of that guarantee, not a behaviour change.
     */
    private function hasNoBrand(): bool
    {
        return trim((string) $this->brandId) === '';
    }

    /** Whether a real category was actually given, not just an empty string that slipped past the constructor's own normalization. */
    private function hasCategory(): bool
    {
        return ! empty(trim((string) $this->categoryId));
    }

    /**
     * Identifies this exact walk -- service, brand and category together, the
     * same triple the constructor takes -- so a saved cursor is only ever read
     * back by another dispatch for the identical walk, never a different brand
     * or category that happens to share a service.
     */
    private function cursorCacheKey(): string
    {
        return 'g2g-products-cursor:'.$this->serviceId.'|'.$this->brandId.'|'.($this->categoryId ?? '');
    }

    public function handle(G2GService $g2g): void
    {
        $logContext = "Service: {$this->serviceId} | Brand: {$this->brandName} ({$this->brandId})";
        if ($this->categoryId) {
            $logContext .= " | Category: {$this->categoryId}";
        }

        // Category-only discovery (no brand at all -- see the constructor's own
        // docblock) must query G2G with category_id alone. G2G's /v2/products
        // rejects service_id alongside category_id with no brand_id present
        // ("service_id is not required when category_id is exists"), which this
        // job only ever hit once category discovery started dispatching with a
        // blank brand -- a brand-based dispatch (still sending brand_id) is
        // unaffected and keeps sending service_id exactly as before. service_id
        // is still what every row is written to g2g_products under below; only
        // the outgoing query for this one shape omits it.
        $queryServiceId = ($this->hasNoBrand() && $this->hasCategory())
            ? ''
            : $this->serviceId;

        try {
            // Resumed from a throttled retry's last successfully processed page,
            // if one is on record for this exact walk -- otherwise this is a
            // fresh dispatch and starts at page 1, same as before.
            $after = Cache::get($this->cursorCacheKey());
            $anyUpserted = false;

            do {
                $response = $g2g->products($queryServiceId, $this->brandId, $this->categoryId, false, $after);

                if (isset($response['code']) && $response['code'] != 20000001) {
                    throw new Exception('G2G API Error: '.$response['code'].' - '.($response['message'] ?? ''));
                }

                if (! isset($response['payload']['product_list']) || ! is_array($response['payload']['product_list'])) {
                    break;
                }

                $products = $response['payload']['product_list'];

                $upsertData  = [];
                $seenBrands  = [];

                foreach ($products as $product) {
                    $productId = trim($product['product_id'] ?? '');

                    if (empty($productId)) {
                        continue;
                    }

                    // The product's own brand_id/brand_name from the API response,
                    // not the job's constructor value -- the two only ever agreed
                    // because this job used to be dispatched per brand exclusively,
                    // where every row genuinely shares it. Category-based discovery
                    // dispatches with no brand at all (one category page holds many
                    // brands), so trusting the constructor value there would have
                    // written every discovered product under the same wrong,
                    // possibly blank, brand_id -- corrupting exactly the column a
                    // brand-scoped lookup elsewhere in the app depends on.
                    $brandId = trim((string) ($product['brand_id'] ?? '')) ?: $this->brandId;

                    if ($brandId === '') {
                        // Nothing to key g2g_products.brand_id (NOT NULL) on for
                        // this row -- skip it rather than write a blank one.
                        continue;
                    }

                    $brandName = trim((string) ($product['brand_name'] ?? '')) ?: $this->brandName;

                    $upsertData[] = [
                        'product_id' => $productId,
                        'service_id' => $this->serviceId,
                        'brand_id' => $brandId,
                        'category_id' => $this->categoryId,
                        'product_name' => trim($product['product_name'] ?? 'Unknown Product'),
                        'service_name' => trim($product['service_name'] ?? null),
                        'brand_name' => $brandName,
                        'region_name' => trim($product['region_name'] ?? null),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];

                    // A brand discovered this way -- one a category walk turned up
                    // that never made it into g2g_brands because G2G's own brand
                    // listing stops at 1,000 per service -- is backfilled from the
                    // same response data, the same table ProcessG2GBrandsSync
                    // already writes. Keyed the same way it does, so an existing
                    // row is simply refreshed rather than duplicated.
                    $seenBrands[$this->serviceId.'|'.$brandId] = [
                        'service_id' => $this->serviceId,
                        'brand_id'   => $brandId,
                        'brand_name' => $brandName,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                }

                if (! empty($upsertData)) {
                    G2GProduct::upsert(
                        $upsertData,
                        ['product_id'],
                        ['category_id', 'product_name', 'service_name', 'brand_name', 'region_name', 'updated_at']
                    );

                    $anyUpserted = true;
                }

                if (! empty($seenBrands)) {
                    G2GBrand::upsert(array_values($seenBrands), ['service_id', 'brand_id'], ['brand_name', 'updated_at']);
                }

                $after = isset($response['payload']['after']) ? trim($response['payload']['after']) : null;

                // Saved after this page's own upserts have already landed, so a
                // throttle on the *next* request resumes here rather than
                // repeating a page already written -- and rather than losing it
                // entirely and walking from page 1 again, which is what used to
                // happen: this whole do-while sat inside one try/catch, so any
                // exception here dropped $after along with it.
                if ($after !== null && $after !== '') {
                    Cache::put($this->cursorCacheKey(), $after, now()->addHours(self::CURSOR_TTL_HOURS));
                }

                usleep(200000);

            } while ($after);

            // The walk reached its own natural end -- nothing left to resume, so
            // a fresh dispatch later (the next scheduled run, or a manual retry)
            // must start at page 1 again, not read a cursor from a walk that
            // already finished.
            Cache::forget($this->cursorCacheKey());

            if ($anyUpserted) {
                // G2G's product catalogue just changed, so the cached product lists
                // that the listing job reads are out of date. Clearing here is what
                // keeps caching safe: a new G2G product is visible on the next
                // listing run rather than six hours later.
                G2GService::flushG2GCache();
            }

        } catch (ApiRateLimitException $e) {
            // Being throttled is back-pressure, not an error.
            //
            // This used to fall into the catch below and log "Skipping", which
            // silently discarded the work: a 250-job run produced one product
            // because 192 of the jobs were thrown away the moment the per-minute
            // ceiling was reached. Put it back on the queue instead, so the run
            // takes longer rather than losing most of the catalogue.
            Log::info("[G2G SYNC] Throttled on [{$logContext}]; retrying in {$e->retryAfterSeconds}s.");

            $this->release($e->retryAfterSeconds);
        } catch (Exception $e) {
            Log::error("Skipping product sync due to error [{$logContext}]: ".$e->getMessage());
        }
    }
}
