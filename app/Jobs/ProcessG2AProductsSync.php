<?php

namespace App\Jobs;

use App\Models\G2AProduct;
use App\Models\SyncLog;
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
     * The SyncLog row for the whole walk, carried across a throttle-and-resume
     * the same way CURSOR_CACHE_KEY carries the page -- so a throttled run
     * updates the one row already showing "running" instead of leaving it
     * stranded while a second row starts, and the admin Sync Logs screen
     * actually shows something happened. Before this, this job never wrote
     * to sync_logs at all (only Log::info/Log::error, to the server's own
     * log file) -- confirmed the client's own report: triggering a G2A sync
     * showed nothing here, even though the job was genuinely running.
     */
    private const LOG_ID_CACHE_KEY = 'g2a-products-sync-log-id';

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

        $syncLog = $this->resumeOrStartLog($page);
        $totalSeen = 0;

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
                    $message = "Malformed or failed response from G2A on page {$page}; stopping this run without clearing the resume cursor.";
                    Log::error('[G2A PRODUCTS SYNC] '.$message);

                    $syncLog->update([
                        'status'       => 'failed',
                        'total_count'  => $totalSeen,
                        'message'      => $message,
                        'completed_at' => now(),
                    ]);
                    Cache::forget(self::LOG_ID_CACHE_KEY);

                    return;
                }

                $docs = $response['docs'];

                if (empty($docs)) {
                    break;
                }

                $totalSeen += count($docs);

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

                // Kept current page by page, not only at the end -- a long
                // walk watched on the Sync Logs screen should show it is
                // actually making progress, not sit on 0 until it finishes.
                $syncLog->update(['total_count' => $totalSeen]);

                $page++;

                usleep(200000);

            } while (count($docs) > 0);

            // The walk reached its own natural end (a short/empty page) --
            // nothing left to resume, so the next dispatch starts at page 1.
            Cache::forget(self::CURSOR_CACHE_KEY);
            Cache::forget(self::LOG_ID_CACHE_KEY);

            $syncLog->update([
                'status'       => 'success',
                'total_count'  => $totalSeen,
                'message'      => sprintf(
                    'Synced %d product(s) from G2A this run. %d cached locally in total.',
                    $totalSeen,
                    G2AProduct::count()
                ),
                'completed_at' => now(),
            ]);

        } catch (ApiRateLimitException $e) {
            // Being throttled is back-pressure, not a failure -- see
            // ProcessG2GProductsSync's own identical branch. The page
            // cursor from the last successfully-written page is already
            // saved above, so the retried dispatch resumes rather than
            // re-walking from page 1. The log stays "running" (sync_logs has
            // no "throttled" status) and LOG_ID_CACHE_KEY is deliberately
            // left in place so the resumed dispatch updates this same row
            // instead of starting a second one.
            Log::info("[G2A PRODUCTS SYNC] Throttled on page {$page}; retrying in {$e->retryAfterSeconds}s.");

            $syncLog->update([
                'total_count' => $totalSeen,
                'message'     => "Throttled on page {$page}; retrying in {$e->retryAfterSeconds}s. {$totalSeen} synced so far this run.",
            ]);

            $this->release($e->retryAfterSeconds);
        }
    }

    /**
     * The same SyncLog row across a throttle-and-resume, a fresh one for a
     * genuinely new walk -- paired with CURSOR_CACHE_KEY the same way: a
     * cached log id only means something while its matching page cursor is
     * also still live (both share the walk's own lifetime), so a stale log
     * id left over from an expired cursor is never reused for an unrelated
     * new run.
     */
    private function resumeOrStartLog(int $page): SyncLog
    {
        // Whether this is a resume is decided by the cached log id itself,
        // not by page > 1 -- a throttle can land on page 1 just as easily as
        // any other page (nothing has advanced yet), and page > 1 would then
        // wrongly read as "fresh start", losing the still-running row to an
        // orphaned second one.
        $cachedLogId = Cache::get(self::LOG_ID_CACHE_KEY);
        $existing = $cachedLogId ? SyncLog::find($cachedLogId) : null;

        if ($existing !== null) {
            return $existing;
        }

        $syncLog = SyncLog::create([
            'provider'   => 'g2a',
            'type'       => 'catalog_sync',
            'entity'     => 'G2AProduct',
            'status'     => 'running',
            'started_at' => now(),
            'message'    => $page > 1
                ? "Resuming the catalogue walk from page {$page}."
                : 'Starting a full G2A catalogue walk.',
        ]);

        Cache::put(self::LOG_ID_CACHE_KEY, $syncLog->id, now()->addHours(self::CURSOR_TTL_HOURS));

        return $syncLog;
    }
}
