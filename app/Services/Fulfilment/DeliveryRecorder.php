<?php

namespace App\Services\Fulfilment;

use App\Models\OrderDelivery;
use App\Services\Suppliers\Data\DeliveredItem;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;

/**
 * Writes what was delivered against the order it was delivered for.
 *
 * Kept apart from the connectors because the marketplace side owns the order
 * reference and the connectors do not know it — and apart from the controller
 * because every marketplace will need this, not just G2G.
 */
class DeliveryRecorder
{
    /**
     * Record deliveries for an order.
     *
     * Safe to call twice for the same order: a repeat is absorbed by the unique
     * index rather than producing a second row. That matters because G2G retries
     * webhook deliveries, and a retry that reached this point would otherwise
     * duplicate the buyer's codes.
     *
     * @param  DeliveredItem[]  $items
     * @return int How many were newly recorded
     */
    public function record(
        string $marketplace,
        string $orderReference,
        array $items,
        ?string $supplierKey = null,
        ?string $supplierReference = null,
        ?int $productId = null,
    ): int {
        $recorded = 0;

        foreach ($items as $item) {
            if (! $item instanceof DeliveredItem || trim($item->value) === '') {
                continue;
            }

            try {
                OrderDelivery::create([
                    'marketplace'        => $marketplace,
                    'order_reference'    => $orderReference,
                    'product_id'         => $productId,
                    'delivery_type'      => $item->type,
                    'delivery_value'     => $item->value,
                    'delivery_meta'      => $item->meta ?: null,
                    'supplier_key'       => $supplierKey,
                    'supplier_reference' => $supplierReference,
                    'delivered_at'       => now(),
                ]);

                $recorded++;
            } catch (UniqueConstraintViolationException) {
                // Already recorded for this order. Expected on a webhook retry.
                Log::info('[DELIVERY] Skipped a delivery already recorded for '.$orderReference, [
                    'marketplace' => $marketplace,
                    'type'        => $item->type,
                ]);
            }
        }

        if ($recorded > 0) {
            // Masked deliberately. This line exists to prove delivery happened, and
            // the values themselves are what the buyer paid for.
            Log::info('[DELIVERY] Recorded '.$recorded.' item(s) for '.$orderReference, [
                'marketplace' => $marketplace,
                'supplier'    => $supplierKey,
                'items'       => array_map(fn (DeliveredItem $i) => $i->masked(), $items),
            ]);
        }

        return $recorded;
    }
}
