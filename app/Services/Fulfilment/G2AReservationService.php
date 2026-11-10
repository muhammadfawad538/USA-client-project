<?php

namespace App\Services\Fulfilment;

use App\Models\G2AReservation;
use App\Models\MarketplaceListing;
use App\Models\MarketplaceOrder;
use App\Models\OrderDelivery;
use App\Models\Product;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The inbound half of G2A's confirmed dropshipping Merchant API contract:
 * G2A calls DigVault, not the other way around. Confirmed from the official
 * "User guide to G2A API" PDF's own "Dropshipping flow" diagram (Customer ->
 * G2A -> Merchant) and directly from the client:
 *
 *   POST   /reservation                  array of {product_id, quantity, additional_data}
 *   PUT    /reservation/{reservation_id} renew
 *   DELETE /reservation/{reservation_id} release
 *   POST   /order                        {reservation_id, g2a_order_id}
 *   GET    /order/{order_id}/inventory   poll until ready
 *
 * An earlier version of this integration built these as *outbound* calls to
 * G2A's own host -- exactly backwards. This class is the corrected,
 * server-side implementation; App\Http\Controllers\G2A\MerchantApiController
 * is the thin HTTP layer in front of it.
 *
 * Reuses the existing fulfilment core unchanged: OrderFulfilment (preflight,
 * currency, atomic claim, supplier routing, delivery recording) and
 * FulfilmentRecovery (retrying a held/claimed order) are exactly the same
 * classes the G2G webhook path uses. The only thing genuinely new here is
 * the reservation bookkeeping this contract requires ahead of a purchase,
 * and translating G2A's product_id/quantity/additional_data shape into the
 * orderData array OrderFulfilment already expects.
 *
 * Confirmed facts this class relies on (the official User Guide, page 19's
 * limits table, and the client directly): reservation lifetime is 30
 * minutes; POST /order answers 200 with stock/inventory, or 202 ("Order
 * created without stock") when the purchase has not completed yet;
 * inventory items carry id, value and an optional kind.
 *
 * NOT confirmed, and therefore deliberately left as this engagement's own
 * conservative choice rather than invented as if from the contract: the
 * exact per-stock-item response field names beyond product_id (echoed back
 * from the request, not a new name), the authentication scheme G2A uses to
 * call in (see G2AMerchantAuth), and the literal error response body shape
 * (kept to a plain {"message": "..."} so a real HTTP status code still
 * carries the actual meaning).
 */
class G2AReservationService
{
    /** Confirmed: "Time to keep reservation active: 30 minutes" (User Guide, p.19). */
    public const RESERVATION_TTL_MINUTES = 30;

    public function __construct(
        private readonly OrderFulfilment $fulfilment,
        private readonly FulfilmentRecovery $recovery,
    ) {}

    /**
     * POST /reservation.
     *
     * All-or-nothing: if any requested product cannot be resolved to exactly
     * one of our G2A listings, or has no live supplier stock, the whole
     * reservation is refused rather than partially granted -- matching the
     * diagram's own single "In stock?" gate, not a per-item one.
     *
     * @param  array<int, array{product_id: mixed, quantity: mixed, additional_data?: mixed}>  $requestedItems
     * @return array{status: string, reservation_id?: string, stock?: array, error?: string}
     */
    public function reserve(array $requestedItems): array
    {
        if ($requestedItems === []) {
            return ['status' => 'invalid', 'error' => 'No items were given to reserve.'];
        }

        $resolved = [];

        foreach ($requestedItems as $requested) {
            $productId = trim((string) ($requested['product_id'] ?? ''));
            $quantity  = max(1, (int) ($requested['quantity'] ?? 1));

            if ($productId === '') {
                return ['status' => 'invalid', 'error' => 'An item is missing its product_id.'];
            }

            $listing = $this->resolveListing($productId);

            if ($listing === null) {
                return ['status' => 'out_of_stock', 'error' => "No product of ours is mapped to G2A item {$productId}."];
            }

            $product = $listing->product;

            if ($product === null || ! $product->hasLiveSupply()) {
                return ['status' => 'out_of_stock', 'error' => "\"{$listing->product?->name}\" (G2A item {$productId}) has no supplier stock right now."];
            }

            $resolved[] = [
                'g2a_product_id'      => $productId,
                'quantity'            => $quantity,
                'additional_data'     => $requested['additional_data'] ?? null,
                'product_id'          => $product->id,
                'marketplace_order_id' => null,
            ];
        }

        $reservation = G2AReservation::create([
            'reservation_id' => (string) Str::uuid(),
            'status'         => G2AReservation::STATUS_RESERVED,
            'items'          => $resolved,
            'expires_at'     => now()->addMinutes(self::RESERVATION_TTL_MINUTES),
        ]);

        Log::info('[G2A RESERVATION] Reserved '.count($resolved).' item(s) as '.$reservation->reservation_id);

        return [
            'status'         => 'ok',
            'reservation_id' => $reservation->reservation_id,
            'stock'          => array_map(fn ($item) => [
                'product_id' => $item['g2a_product_id'],
                'quantity'   => $item['quantity'],
            ], $resolved),
        ];
    }

    /** PUT /reservation/{reservation_id}. */
    public function renew(string $reservationId): array
    {
        $reservation = G2AReservation::where('reservation_id', $reservationId)->first();

        if ($reservation === null) {
            return ['status' => 'not_found'];
        }

        if ($reservation->status !== G2AReservation::STATUS_RESERVED) {
            return ['status' => 'conflict', 'error' => "Reservation is already {$reservation->status}."];
        }

        $reservation->update(['expires_at' => now()->addMinutes(self::RESERVATION_TTL_MINUTES)]);

        return ['status' => 'ok', 'reservation_id' => $reservationId, 'expires_at' => $reservation->expires_at->toIso8601String()];
    }

    /** DELETE /reservation/{reservation_id}. Idempotent: releasing twice is not an error. */
    public function release(string $reservationId): array
    {
        $reservation = G2AReservation::where('reservation_id', $reservationId)->first();

        if ($reservation === null) {
            return ['status' => 'not_found'];
        }

        if ($reservation->status === G2AReservation::STATUS_CONFIRMED) {
            return ['status' => 'conflict', 'error' => 'Reservation is already confirmed as an order.'];
        }

        if ($reservation->status === G2AReservation::STATUS_RESERVED) {
            $reservation->update(['status' => G2AReservation::STATUS_RELEASED]);
        }

        return ['status' => 'ok'];
    }

    /**
     * POST /order.
     *
     * Buys from a supplier through the exact same OrderFulfilment path the
     * G2G webhook uses, one marketplace_orders row per reserved item. A
     * repeat of the same reservation_id+g2a_order_id (G2A retrying a 202)
     * re-enters this method safely: already-purchased items are read back
     * from marketplace_orders rather than bought again, the same claim
     * OrderFulfilment's own atomic UPDATE already guarantees.
     */
    public function confirmOrder(string $reservationId, string $g2aOrderId): array
    {
        $reservation = G2AReservation::where('reservation_id', $reservationId)->first();

        if ($reservation === null) {
            return ['status' => 'not_found'];
        }

        if ($reservation->status === G2AReservation::STATUS_RELEASED) {
            return ['status' => 'conflict', 'error' => 'Reservation was already released.'];
        }

        if ($reservation->isExpired() && $reservation->status === G2AReservation::STATUS_RESERVED) {
            $reservation->update(['status' => G2AReservation::STATUS_EXPIRED]);

            return ['status' => 'expired'];
        }

        if ($reservation->status === G2AReservation::STATUS_CONFIRMED && $reservation->g2a_order_id !== $g2aOrderId) {
            return ['status' => 'conflict', 'error' => 'Reservation was already confirmed against a different order.'];
        }

        $items = $reservation->items;

        // Confirmed the first time this order is seen, or re-read on a
        // retry -- order_id derivation below is the same either way, so
        // this is safe to run again.
        $reservation->update([
            'status'       => G2AReservation::STATUS_CONFIRMED,
            'g2a_order_id' => $g2aOrderId,
        ]);

        return $this->purchaseAndReport($g2aOrderId, $items);
    }

    /** GET /order/{order_id}/inventory. */
    public function inventory(string $g2aOrderId): array
    {
        $reservation = G2AReservation::where('g2a_order_id', $g2aOrderId)->first();

        if ($reservation === null) {
            return ['status' => 'not_found'];
        }

        return $this->purchaseAndReport($g2aOrderId, $reservation->items, retryHeld: true);
    }

    /**
     * Buy whatever in $items is not purchased yet (or retry a held/claimed
     * one, when polled from inventory()), then report 'ready' with every
     * item's delivered keys once all of them are purchased, or 'pending'
     * otherwise -- the 200-vs-202 decision the controller turns into an
     * actual HTTP status.
     */
    private function purchaseAndReport(string $g2aOrderId, array $items, bool $retryHeld = false): array
    {
        $total = count($items);
        $stock = [];
        $allReady = true;

        foreach ($items as $index => $item) {
            $orderId = $this->orderIdFor($g2aOrderId, $index, $total);
            $pricing = $this->pricingFor($item['product_id']);

            // unit_price/currency are persisted on the row itself, not just
            // passed to fulfil() below -- FulfilmentRecovery::retry() (used
            // by inventory()'s own retry-on-poll) rebuilds its orderData
            // from this stored row, not from what this call happened to
            // pass in, so without this a later retry would have no
            // currency to work with and hold all over again for a
            // different reason.
            $order = MarketplaceOrder::updateOrCreate(
                ['marketplace' => MarketplaceOrder::MARKETPLACE_G2A, 'order_id' => $orderId],
                [
                    'product_id'        => (string) $item['g2a_product_id'],
                    'purchased_qty'     => $item['quantity'],
                    'unit_price'        => $pricing['unit_price'],
                    'currency'          => $pricing['checkout_currency'],
                    'checkout_currency' => $pricing['checkout_currency'],
                ]
            );

            // G2A's own POST /order is the confirmed sale (reservation is only
            // a hold on stock, before that) -- not mass-assignable, same
            // reasoning as the G2G webhook's own payment_confirmed_at set.
            // FulfilmentRecovery::canRetry() reads this before a held order
            // may be retried.
            if ($order->payment_confirmed_at === null) {
                $order->forceFill(['payment_confirmed_at' => now()])->save();
            }

            if ($order->fulfillment_status !== 'purchased') {
                if ($retryHeld && $this->recovery->canRetry($order)) {
                    $this->recovery->retry($order);
                    $order->refresh();
                } elseif ($order->fulfillment_claimed_at === null && $order->fulfillment_status === null) {
                    $this->fulfilment->fulfil(MarketplaceOrder::MARKETPLACE_G2A, [
                        'order_id'      => $orderId,
                        'product_id'    => (string) $item['g2a_product_id'],
                        'purchased_qty' => $item['quantity'],
                        ...$pricing,
                    ]);
                    $order->refresh();
                }
            }

            if ($order->fulfillment_status !== 'purchased') {
                $allReady = false;

                continue;
            }

            $stock[] = [
                'product_id' => $item['g2a_product_id'],
                'inventory'  => $this->inventoryFor($orderId),
            ];
        }

        return $allReady
            ? ['status' => 'ready', 'stock' => $stock]
            : ['status' => 'pending'];
    }

    /**
     * The currency/price OrderFulfilment's own PurchasePreflight needs are
     * never given by this contract at all -- no price or currency appears
     * anywhere in {product_id, quantity, additional_data} or
     * {reservation_id, g2a_order_id}. Supplied from our own current G2A
     * listing (kept live by SyncProductToG2AJob) rather than left unset:
     * PurchasePreflight's below-cost check is real protection, and it can
     * only run against a real number.
     */
    private function pricingFor(int $localProductId): array
    {
        $listing = MarketplaceListing::forMarketplace(MarketplaceListing::MARKETPLACE_G2A)
            ->where('product_id', $localProductId)
            ->first();

        return [
            'unit_price'        => $listing?->listed_price,
            'checkout_currency' => $listing?->listed_currency,
        ];
    }

    private function inventoryFor(string $orderId): array
    {
        return OrderDelivery::forOrder(MarketplaceOrder::MARKETPLACE_G2A, $orderId)
            ->get()
            ->map(fn (OrderDelivery $delivery) => array_filter([
                'id'    => (string) $delivery->id,
                'value' => $delivery->deliveredText(),
                'kind'  => $delivery->delivery_type,
            ]))
            ->all();
    }

    /** One item: the order id is the G2A order id itself. More than one: suffixed, since marketplace_orders is one claim per row. */
    private function orderIdFor(string $g2aOrderId, int $index, int $total): string
    {
        return $total > 1 ? "{$g2aOrderId}#{$index}" : $g2aOrderId;
    }

    /**
     * The single G2A listing mapped to this product id, or null if there is
     * none or more than one -- ambiguity is refused, not guessed at, the
     * same rule PurchasePreflight::resolveG2AMapping() already applies to
     * an offer id.
     */
    private function resolveListing(string $productId): ?MarketplaceListing
    {
        $matches = MarketplaceListing::with('product')
            ->forMarketplace(MarketplaceListing::MARKETPLACE_G2A)
            ->where('external_product_id', $productId)
            ->get();

        if ($matches->count() !== 1) {
            if ($matches->count() > 1) {
                Log::critical('[G2A RESERVATION] More than one product is mapped to G2A item '.$productId);
            }

            return null;
        }

        return $matches->first();
    }
}
