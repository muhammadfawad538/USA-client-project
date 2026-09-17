<?php

namespace App\Jobs;

use App\Models\G2GProductPricing;
use App\Services\G2GService;
use Exception;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ProcessG2GProductPricingSync implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 2;

    public $backoff = 5;

    protected string $productId;

    protected array $attributesPayload;

    public function __construct(string $productId, array $attributesPayload)
    {
        // Bulk catalogue metadata, kept off the priority queue so it never makes
        // a manual single-product push (g2g-priority) wait behind it.
        $this->onQueue('g2g-bulk');

        $this->productId = trim($productId);
        $this->attributesPayload = $attributesPayload;
    }

    public function handle(G2GService $g2g): void
    {

        try {
            $response = $g2g->getProductPricing($this->productId, $this->attributesPayload, 'USD');

            if (isset($response['code']) && $response['code'] != 20000001) {
                return;
            }

            if (! isset($response['payload'])) {
                return;
            }

            $payload = $response['payload'];

            G2GProductPricing::updateOrCreate(
                ['product_id' => $this->productId],
                [
                    'currency' => $payload['currency'] ?? 'USD',
                    'recommended_price' => $payload['recommended_price'] ?? null,
                    'last_transaction_price' => $payload['last_transaction_price'] ?? null,
                    'lowest_prices' => $payload['lowest_prices'] ?? [],
                    'query_attributes' => $this->attributesPayload,
                ]
            );

            usleep(200000);

        } catch (Exception $e) {
            Log::error("Failed to sync price for Product {$this->productId}: ".$e->getMessage());
        }
    }
}
