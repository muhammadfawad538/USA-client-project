<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use App\Services\G2GService;
use App\Services\Exceptions\ApiRateLimitException;
use App\Models\G2GBrand;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Exception;

class ProcessG2GBrandsSync implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 3;

    public $backoff = 10;

    /**
     * Being throttled is back-pressure, not a broken job -- same reasoning and
     * same window as ProcessG2GProductsSync's own retryUntil(). Every brand-sync
     * job dispatched by g2g:sync-brands draws on the same shared per-minute G2G
     * budget (ApiThrottle, keyed per API not per job), all landing on the queue
     * together with no spacing between dispatches. A service whose walk needs
     * more than one page can have its *first* page succeed and its *second*
     * throttled purely by that shared congestion, not by anything G2G itself
     * refused -- and with only $tries quick attempts, that previously failed the
     * job for good after a few seconds, leaving it stuck on whatever the first
     * page alone returned. Two hours gives it room to wait the congestion out
     * instead.
     */
    public function retryUntil(): \DateTimeInterface
    {
        return now()->addHours(2);
    }

    /**
     * How many brands G2G will list for one service before it stops.
     *
     * Measured, not documented: the first page returns a thousand and the cursor it
     * hands back yields an empty second page. Brands past that point exist on G2G
     * and cannot be reached by listing at all.
     */
    private const API_BRAND_CAP = 1000;

    /**
     * How long a saved pagination progress is trusted before a fresh dispatch
     * for the same service is treated as a brand new walk rather than a resume.
     *
     * Longer than retryUntil()'s own 2-hour window, so progress a throttled
     * retry still legitimately needs never expires mid-wait. Short enough that
     * a job abandoned for good does not have tomorrow's scheduled dispatch
     * quietly resume from a day-old, possibly stale, cursor instead of walking
     * the service from the start.
     */
    private const CURSOR_TTL_HOURS = 3;

    protected string $serviceId;
    protected string $serviceName;

    public function __construct(string $serviceId, string $serviceName)
    {
        // Bulk catalogue metadata, kept off the priority queue so it never makes
        // a manual single-product push (g2g-priority) wait behind it.
        $this->onQueue('g2g-bulk');

        $this->serviceId = trim($serviceId);
        $this->serviceName = trim($serviceName);
    }

    /** Identifies this service's own walk -- a saved cursor is only ever read back for the same service. */
    private function cursorCacheKey(): string
    {
        return 'g2g-brands-progress:'.$this->serviceId;
    }

    public function handle(G2GService $g2g): void
    {
        Log::info("Starting Background Brand Sync via Queue for: {$this->serviceName} (ID: {$this->serviceId})");

        if (empty($this->serviceId)) {
            Log::warning("Skipping Brand Sync. Service ID is empty.");
            return;
        }

        // Resumed from a throttled retry's last successfully processed page, if
        // one is on record for this service -- otherwise this is a fresh
        // dispatch and starts at page 1, same as before. $activeBrandIds and
        // $totalSynced must resume alongside $after, not just the cursor: the
        // retire step below deletes any brand not in $activeBrandIds, and if a
        // resume started that list empty again it would only ever hold brands
        // seen *after* the resume point -- wrongly retiring every brand a
        // pre-throttle page already correctly wrote.
        $progress       = Cache::get($this->cursorCacheKey(), []);
        $after          = $progress['after'] ?? null;
        $totalSynced    = $progress['total_synced'] ?? 0;
        $activeBrandIds = $progress['active_brand_ids'] ?? [];

        // Set only when the walk runs out of pages of its own accord. Every early
        // exit below leaves it false, which is what stops the retire step running
        // on partial data.
        $completed = false;

        do {
            try {
                $response = $g2g->brands($this->serviceId, $after);

                if (isset($response['code']) && $response['code'] != 20000001) {
                    Log::error("G2G Brand API Error [" . $response['code'] . "] for service {$this->serviceName}: " . ($response['message'] ?? ''));
                    break;
                }

                if (!isset($response['payload']['brand_list'])) {
                    Log::warning("No brands found in payload for service: {$this->serviceName}");
                    break;
                }

                $brands = $response['payload']['brand_list'];
                $upsertData = [];

                foreach ($brands as $brand) {
                    $cleanBrandId = trim($brand['brand_id'] ?? '');

                    if (empty($cleanBrandId)) {
                        continue;
                    }

                    $upsertData[] = [
                        'brand_id'   => $cleanBrandId,
                        'service_id' => $this->serviceId,
                        'brand_name' => trim($brand['brand_name'] ?? ''),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];

                    $activeBrandIds[] = $cleanBrandId;
                }

                if (!empty($upsertData)) {
                    // Matched on the pair: a brand offered under two services is two rows,
                    // and keying on brand_id alone made the second overwrite the first.
                    G2GBrand::upsert($upsertData, ['service_id', 'brand_id'], ['brand_name', 'updated_at']);
                    $totalSynced += count($upsertData);
                }

                $after = isset($response['payload']['after']) ? trim($response['payload']['after']) : null;

                // Saved after this page's own upsert has already landed, so a
                // throttle on the *next* request resumes here -- cursor, brands
                // seen so far, and the running total together -- rather than
                // repeating a page already written, or losing everything and
                // walking from page 1 again as used to happen: this whole
                // do-while used to have nothing surviving past a single
                // iteration's own try/catch.
                if ($after !== null && $after !== '') {
                    Cache::put($this->cursorCacheKey(), [
                        'after'            => $after,
                        'total_synced'     => $totalSynced,
                        'active_brand_ids' => $activeBrandIds,
                    ], now()->addHours(self::CURSOR_TTL_HOURS));
                }

                usleep(300000);

            } catch (ApiRateLimitException $e) {
                // Being throttled is back-pressure, not an error -- see
                // retryUntil()'s own docblock above for why this needed its own
                // branch. Retried using G2G's own suggested delay rather than the
                // fixed $backoff, and never counted as the same kind of failure
                // a genuine API/network error is below.
                Log::info("[G2G BRANDS] Throttled fetching brands for {$this->serviceName}; retrying in {$e->retryAfterSeconds}s.");
                $this->release($e->retryAfterSeconds);
                return;
            } catch (Exception $e) {
                Log::error("Failed fetching brands for {$this->serviceName}: " . $e->getMessage());
                $this->release($this->backoff);
                return;
            }

            if ($after === null || $after === '') {
                $completed = true;
            }

        } while ($after);

        if ($completed) {
            // The walk reached its own natural end -- nothing left to resume, so
            // a fresh dispatch later (tomorrow's schedule, or a manual retry)
            // must start at page 1 again, not read a cursor from a walk that
            // already finished.
            Cache::forget($this->cursorCacheKey());
        }

        /*
         * Only a run that walked the whole list may delete anything.
         *
         * This used to delete every brand it had not seen, whatever the reason it
         * stopped. So a run that broke out early on an API error, or hit G2G's cap
         * of a thousand brands per service, deleted the rest of the catalogue as
         * though G2G had dropped them — and the next matching report then reported
         * brands as unavailable that were on G2G all along.
         *
         * Same rule as the supplier catalogue sync: an absent record is only
         * evidence of removal if the walk actually completed.
         */
        if ($completed && ! empty($activeBrandIds)) {
            $removed = G2GBrand::where('service_id', $this->serviceId)
                ->whereNotIn('brand_id', $activeBrandIds)
                ->delete();

            if ($removed > 0) {
                Log::info("[G2G BRANDS] Retired {$removed} brand(s) no longer offered under {$this->serviceName}.");
            }
        } elseif (! $completed) {
            Log::warning(
                "[G2G BRANDS] {$this->serviceName} did not finish its walk, so nothing was retired. "
                ."Kept {$totalSynced} brand(s) already on record."
            );
        }

        /*
         * G2G stops at a thousand brands per service and offers no further cursor,
         * so anything past that cannot be enumerated at all. Aircash and NFLX are
         * both beyond it, which is why they never appeared in our catalogue while
         * being plainly visible on G2G's own site. Worth stating loudly: it means
         * brand enumeration cannot be the way products are matched for G2G.
         */
        if ($totalSynced >= self::API_BRAND_CAP) {
            Log::warning(
                "[G2G BRANDS] {$this->serviceName} returned {$totalSynced} brands, at or beyond G2G's "
                .'enumeration cap. Brands past this point are not reachable by listing and must be mapped by hand.'
            );
        }

        Log::info("Completed Background Brand Sync. Total {$totalSynced} brands synced for {$this->serviceName}.");
    }
}