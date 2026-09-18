<?php

namespace App\Jobs;

use App\Models\G2GProduct;
use App\Services\Exceptions\ApiRateLimitException;
use App\Services\G2GService;
use Exception;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ProcessG2GProductsSync implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 2;

    public $backoff = 5;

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

    public function __construct(string $serviceId, string $brandId, string $brandName, ?string $categoryId = null)
    {
        $this->serviceId = trim($serviceId);
        $this->brandId = trim($brandId);
        $this->brandName = trim($brandName);
        $this->categoryId = $categoryId ? trim($categoryId) : null;
    }

    public function handle(G2GService $g2g): void
    {
        $logContext = "Service: {$this->serviceId} | Brand: {$this->brandName} ({$this->brandId})";
        if ($this->categoryId) {
            $logContext .= " | Category: {$this->categoryId}";
        }

        try {
            $after = null;
            $anyUpserted = false;

            do {
                $response = $g2g->products($this->serviceId, $this->brandId, $this->categoryId, false, $after);

                if (isset($response['code']) && $response['code'] != 20000001) {
                    throw new Exception('G2G API Error: '.$response['code'].' - '.($response['message'] ?? ''));
                }

                if (! isset($response['payload']['product_list']) || ! is_array($response['payload']['product_list'])) {
                    break;
                }

                $products = $response['payload']['product_list'];

                $upsertData = [];

                foreach ($products as $product) {
                    $productId = trim($product['product_id'] ?? '');

                    if (empty($productId)) {
                        continue;
                    }

                    $upsertData[] = [
                        'product_id' => $productId,
                        'service_id' => $this->serviceId,
                        'brand_id' => $this->brandId,
                        'category_id' => $this->categoryId,
                        'product_name' => trim($product['product_name'] ?? 'Unknown Product'),
                        'service_name' => trim($product['service_name'] ?? null),
                        'brand_name' => trim($product['brand_name'] ?? $this->brandName),
                        'region_name' => trim($product['region_name'] ?? null),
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

                $after = isset($response['payload']['after']) ? trim($response['payload']['after']) : null;

                usleep(200000);

            } while ($after);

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
