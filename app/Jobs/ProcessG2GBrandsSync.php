<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use App\Services\G2GService;
use App\Models\G2GBrand;
use Illuminate\Support\Facades\Log;
use Exception;

class ProcessG2GBrandsSync implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 3;

    public $backoff = 10;

    /**
     * How many brands G2G will list for one service before it stops.
     *
     * Measured, not documented: the first page returns a thousand and the cursor it
     * hands back yields an empty second page. Brands past that point exist on G2G
     * and cannot be reached by listing at all.
     */
    private const API_BRAND_CAP = 1000;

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

    public function handle(G2GService $g2g): void
    {
        Log::info("Starting Background Brand Sync via Queue for: {$this->serviceName} (ID: {$this->serviceId})");

        if (empty($this->serviceId)) {
            Log::warning("Skipping Brand Sync. Service ID is empty.");
            return;
        }

        $after = null;
        $totalSynced = 0;
        $activeBrandIds = [];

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

                usleep(300000);

            } catch (Exception $e) {
                Log::error("Failed fetching brands for {$this->serviceName}: " . $e->getMessage());
                $this->release($this->backoff);
                return;
            }

            if ($after === null || $after === '') {
                $completed = true;
            }

        } while ($after);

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