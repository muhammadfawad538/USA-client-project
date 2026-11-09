<?php

namespace App\Services\Fulfilment;

use App\Models\MarketplaceOrder;
use App\Services\AdminAlertService;
use App\Services\Marketplaces\MarketplaceCurrency;
use App\Services\Suppliers\AbstractSupplierConnector;
use App\Services\Suppliers\SupplierRoutingEngine;
use Illuminate\Support\Facades\Log;

/**
 * Buying an order from a supplier, from the checks to the delivery record.
 *
 * Lifted out of the G2G webhook so there is exactly one purchase path. Two callers
 * need it and they must not diverge: the webhook, when an order first arrives, and
 * an operator retrying an order that was held. A second implementation of "buy this"
 * is how one of them quietly loses a safeguard the other has.
 *
 * The order of operations is deliberate and worth preserving:
 *
 *   1. preflight        is this the right product, at a sane quantity and price
 *   2. currency         never guessed; an unstated one stops the purchase
 *   3. claim            the last gate, atomic, so two deliveries buy once
 *   4. route            cheapest supplier first, falling back on refusals only
 *   5. record           what was delivered, against the order
 *
 * Steps 1 and 2 come before the claim on purpose: they fail for reasons an operator
 * fixes and retries, so they must not burn it.
 */
class OrderFulfilment
{
    public function __construct(
        private readonly PurchasePreflight $preflight,
        private readonly SupplierRoutingEngine $routing,
        private readonly DeliveryRecorder $deliveries,
        private readonly AdminAlertService $alerts,
    ) {}

    /**
     * @param  array  $orderData  the marketplace's order payload, or its stored equivalent
     */
    public function fulfil(string $marketplace, array $orderData): FulfilmentOutcome
    {
        $orderId = (string) ($orderData['order_id'] ?? '');

        $preflight = $this->preflight->check($marketplace, $orderData);

        if (! $preflight->approved) {
            return $this->hold($marketplace, $orderId, $preflight->reason, $preflight->product);
        }

        $product  = $preflight->product;
        $currency = MarketplaceCurrency::resolve($orderData);

        if ($currency === null) {
            return $this->hold(
                $marketplace,
                $orderId,
                'The marketplace did not state which currency this order was paid in, so it cannot be '
                .'purchased safely. Resolve the order currency before retrying.',
                $product
            );
        }

        $quantity       = max(1, (int) ($orderData['purchased_qty'] ?? 1));
        $idempotencyKey = AbstractSupplierConnector::idempotencyKeyFor($marketplace, $orderId);

        /*
         * Claim the purchase.
         *
         * A conditional UPDATE is atomic in InnoDB, so of two concurrent deliveries
         * for one order exactly one sees a non-zero row count. No supplier is named
         * yet: which one fulfils is decided by routing a moment later, and writing a
         * guess here would leave the wrong name on the order whenever the cheapest
         * supplier declines.
         */
        $claimed = MarketplaceOrder::reference($marketplace, $orderId)
            ->whereNull('fulfillment_claimed_at')
            ->update([
                'fulfillment_status'     => 'claimed',
                'fulfillment_claimed_at' => now(),
            ]);

        if ($claimed === 0) {
            Log::warning("[DOUBLE SPEND BLOCKED] Order {$orderId} already has a fulfilment claim.");

            return FulfilmentOutcome::duplicate(
                'This order has already been sent to a supplier, so no duplicate purchase was made.',
                $product
            );
        }

        $routing = $this->routing->fulfil($product->id, $quantity, $idempotencyKey, [
            'marketplace'     => $marketplace,
            'order_id'        => $orderId,
            'currency'        => strtolower($currency),
            'unit_price'      => $orderData['unit_price'] ?? null,
            // Telecom top-ups deliver to a number rather than as a code.
            'phone_number'    => $orderData['phone_number'] ?? null,
            'recipient_email' => $orderData['buyer_email'] ?? null,
        ]);

        if ($routing->successful()) {
            $deliveredCount = count($routing->order?->deliveries ?? []);
            if ($deliveredCount !== (int)($quantity ?? 0)) {
                // Case B: supplier appeared successful but delivered wrong quantity
                // Treat exactly like SUPPLIER_SILENCE: status unknown, claim kept, no retry
                $holdCode = 'QUANTITY_MISMATCH';

                // Preserve existing held_at if already set (same pattern as hold())
                $order = MarketplaceOrder::reference($marketplace, $orderId)->first();
                $heldAt = ($order && $order->fulfillment_held_at)
                    ? $order->fulfillment_held_at
                    : now();

                MarketplaceOrder::reference($marketplace, $orderId)->update([
                    'fulfillment_status'     => 'unknown',
                    'fulfillment_supplier'   => $routing->supplierKey,
                    'fulfillment_reference'  => $routing->order?->reference ?? $idempotencyKey,
                    'fulfillment_error'      => 'Delivered count ('.$deliveredCount.') does not match ordered quantity ('.$quantity.')',
                    'fulfillment_hold_code'  => $holdCode,
                    'fulfillment_held_at'    => $heldAt,
                ]);

                Log::critical('[QUANTITY MISMATCH] Delivered count does not match ordered quantity.');

                return FulfilmentOutcome::unknown(
                    $routing->supplierKey,
                    'Delivered count ('.$deliveredCount.') does not match ordered quantity ('.$quantity.')',
                    $product,
                    $routing->attempts,
                    $holdCode
                );
            }

            $reference = $routing->order?->reference;

            MarketplaceOrder::reference($marketplace, $orderId)->update([
                'fulfillment_status'     => 'purchased',
                'fulfillment_supplier'   => $routing->supplierKey,
                'fulfillment_reference'  => $reference ?? $idempotencyKey,
                'fulfillment_error'      => null,
                'fulfillment_hold_code'  => null,
                'fulfillment_held_at'    => null,
            ]);

            /*
             * Each connector parses its own supplier's response, so there is one
             * reading of it per supplier rather than one here for all of them.
             * Stored per item because an order can deliver several, and each may be
             * a key, a redemption link or an account callback.
             */
            $this->deliveries->record(
                marketplace: $marketplace,
                orderReference: $orderId,
                items: $routing->order?->deliveries ?? [],
                supplierKey: $routing->supplierKey,
                supplierReference: $reference,
                productId: $product->id,
            );

            return FulfilmentOutcome::purchased($routing->supplierKey, $reference, $product, $routing->attempts);
        }

        /*
         * Not fulfilled, and the two reasons must not be conflated.
         *
         * Silence from a supplier means the order may already exist there, so the
         * claim stays and a person looks at it. Anything else means nothing was
         * bought, and the claim is released so the order stays retryable.
         */
        if ($routing->needsReconciliation()) {
            $holdCode = $this->classifyHoldReason($routing->message);

            // If the supplier already created the order before going quiet, keep its
            // transaction id on this order so the operator can find and link it.
            $supplierTrx = $routing->order?->raw['create_response']['trx'] ?? null;

            MarketplaceOrder::reference($marketplace, $orderId)->update(array_filter([
                'fulfillment_status'     => 'unknown',
                'fulfillment_supplier'   => $routing->supplierKey,
                'fulfillment_reference'  => is_string($supplierTrx) && $supplierTrx !== '' ? $supplierTrx : null,
                'fulfillment_error'      => $routing->message,
                'fulfillment_hold_code'  => $holdCode,
                'fulfillment_held_at'    => now(),
            ], fn ($v) => $v !== null));

            Log::critical('[ROUTING INDETERMINATE] '.$routing->message);

            return FulfilmentOutcome::unknown($routing->supplierKey, $routing->message, $product, $routing->attempts, $holdCode);
        }

        // If all suppliers failed and we need to detect INSUFFICIENT_STOCK from attempts
        if ($routing->attempts && $routing->message && str_contains($routing->message, 'All') && str_contains($routing->message, 'supplier') && str_contains($routing->message, 'failed')) {
            foreach ($routing->attempts as $attempt) {
                $err = $attempt['error'] ?? '';
                if (is_string($err) && (str_contains($err, 'insufficient stock') || str_contains($err, 'not enough stock') || str_contains($err, 'out of stock'))) {
                    return $this->hold($marketplace, $orderId, $err, $product, $routing->attempts);
                }
            }
        }

        return $this->hold($marketplace, $orderId, $routing->message, $product, $routing->attempts);
    }

    /**
     * Stop before buying, and say why on the order itself.
     *
     * Deliberately releases any claim. Everything reaching here is something an
     * operator fixes and retries, so the order has to stay purchasable; a claim left
     * behind would make the retry look like a double spend and be refused.
     */
    private function hold(
        string $marketplace,
        string $orderId,
        ?string $reason,
        $product = null,
        array $attempts = []
    ): FulfilmentOutcome {
        $reason ??= 'This order could not be fulfilled.';

        $holdCode = $this->classifyHoldReason($reason);

        Log::error('[FULFILMENT HELD] '.$reason);

        if ($orderId !== '') {
            $order = MarketplaceOrder::reference($marketplace, $orderId)->first();

            // Set held_at only the FIRST time the order becomes held.
            // Do not reset it on subsequent holds (e.g., retry still failing).
            $heldAt = ($order && $order->fulfillment_status === 'held' && $order->fulfillment_held_at)
                ? $order->fulfillment_held_at
                : now();

            MarketplaceOrder::reference($marketplace, $orderId)->update([
                'fulfillment_status'     => 'held',
                'fulfillment_claimed_at' => null,
                'fulfillment_error'      => $reason,
                'fulfillment_hold_code'  => $holdCode,
                'fulfillment_held_at'    => $heldAt,
            ]);

            $this->alerts->orderFailed($orderId, $reason, ['product_slug' => $product?->slug, 'hold_code' => $holdCode]);
        }

        return FulfilmentOutcome::held($reason, $product, $attempts, $holdCode);
    }

    /**
     * Map the free-text hold reason to a stable code.
     *
     * Keep the existing fulfillment_error text exactly as it is.
     * Only the code is new — used for filtering, alerting, and guidance.
     */
    private function classifyHoldReason(string $reason): string
    {
        return match (true) {
            str_contains($reason, 'listing points at a product that no longer exists') => 'PRODUCT_DELETED',
            str_contains($reason, 'no longer exists') => 'PRODUCT_DELETED',
            str_contains($reason, 'No product of ours is mapped to') && str_contains($reason, 'may have been de-listed') => 'MAPPING_MISSING',
            str_contains($reason, 'covers') && str_contains($reason, 'of our listings') && str_contains($reason, 'did not say which offer was bought') => 'MAPPING_AMBIGUOUS',
            str_contains($reason, 'More than one of our products claims') => 'MAPPING_AMBIGUOUS',
            str_contains($reason, 'has no supplier reference') || str_contains($reason, 'nothing to buy against') || str_contains($reason, 'No supplier currently has product') => 'NO_SUPPLIER_SLUG',
            str_contains($reason, 'listed on the marketplace as') && str_contains($reason, 'but the product is now') => 'DENOMINATION_MISMATCH',
            str_contains($reason, 'above the') && str_contains($reason, 'that are purchased automatically') => 'QUANTITY_OVER_CAP',
            str_contains($reason, 'loses money') || str_contains($reason, 'but costs') && str_contains($reason, 'to buy') => 'BELOW_COST',
            str_contains($reason, 'did not state which currency') => 'CURRENCY_UNRESOLVED',
            // Explicit stock refusal (connector returned a stock shortage message)
            // Must come before ALL_SUPPLIERS_REFUSED because the exhausted message "All X supplier(s) failed..."
            // does not contain the individual supplier's error text
            (str_contains($reason, 'insufficient stock') || str_contains($reason, 'not enough stock') || str_contains($reason, 'out of stock')) => 'INSUFFICIENT_STOCK',
            str_contains($reason, 'All') && str_contains($reason, 'supplier') && str_contains($reason, 'failed') => 'ALL_SUPPLIERS_REFUSED',
            // Supplier silence paths - from RoutingResult::needsManualReconciliation message
            str_contains($reason, 'No confirmed response') && str_contains($reason, 'may already exist') => 'SUPPLIER_SILENCE',
            str_contains($reason, 'went quiet') => 'SUPPLIER_SILENCE',
            str_contains($reason, 'may already have charged') => 'SUPPLIER_SILENCE',
            default => 'UNKNOWN',
        };
    }
}
