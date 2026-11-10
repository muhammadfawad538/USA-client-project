<?php

namespace App\Services\Fulfilment;

use App\Jobs\RecordConsumerSaleJob;
use App\Models\MarketplaceOrder;
use App\Models\WebhookEvent;
use App\Services\G2GService;
use App\Services\Suppliers\Data\DeliveredItem;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Delivering a held or ambiguous order with a code an operator bought by hand.
 *
 * The automatic path failed or refused, so a person buys the item directly from the
 * supplier and types the code in here. This hands that code to the marketplace.
 *
 * Deliberately separate from G2GDeliverySubmitter: that one re-runs the supplier
 * purchase for a held order (FulfilmentRecovery::retry), which is exactly what must
 * not happen here -- the operator has already bought the item, and buying it again
 * would pay twice. This path never contacts a supplier.
 *
 * It fails closed. If the marketplace cannot confirm the order is still waiting for
 * its delivery, nothing is sent, so a code is never given away for an order the buyer
 * has cancelled or that has timed out.
 *
 * Only G2G is supported for now; other marketplaces are refused with a clear reason
 * rather than half-handled.
 */
class ManualFulfilment
{
    /** Live statuses in which G2G is still waiting for our delivery. */
    private const DELIVERABLE = ['to_deliver', 'paid', 'start_delivering', 'delivering', 'order.api_delivery', 'processing'];

    private const CANCELLED = ['cancelled', 'order.cancelled', 'refunded', 'order.refunded'];

    private const TIMED_OUT = ['expired', 'order.expired', 'delivery_timeout', 'timeout', 'timed_out', 'failed'];

    private const DONE = ['completed', 'order.completed', 'delivered', 'partial_delivered', 'awaiting_buyer_confirmation', 'success'];

    public function __construct(
        private readonly G2GService $g2g,
        private readonly DeliveryRecorder $deliveries,
    ) {}

    /**
     * Whether a code may be pushed for this order right now.
     *
     * Always asks the marketplace, never trusts the locally stored status: that is
     * the whole point of the lock.
     *
     * @return array{ok: bool, reason: ?string, live_status: ?string}
     */
    public function check(MarketplaceOrder $order): array
    {
        if ($order->marketplace === MarketplaceOrder::MARKETPLACE_G2A) {
            return $this->checkG2A($order);
        }

        if ($order->marketplace !== MarketplaceOrder::MARKETPLACE_G2G) {
            return $this->locked('Manual delivery is only available for G2G and G2A orders at the moment.');
        }

        if ($order->fulfillment_status === 'purchased' || $order->g2g_delivery_status === 'submitted') {
            return $this->locked('Cannot fulfill: this order has already been delivered.');
        }

        if ($order->g2g_delivery_status === 'submitting') {
            return $this->locked('Cannot fulfill: a delivery for this order is already in progress.');
        }

        $request    = $this->latestDeliveryRequest($order);
        $deliveryId = $order->g2g_delivery_id ?: ($request['id'] ?? null);

        if (empty($deliveryId)) {
            return $this->locked(
                'Cannot fulfill: G2G has not asked for delivery of this order yet (no delivery id). '
                .'Wait for the order to reach "To Deliver", then try again.'
            );
        }

        // G2G puts an expiry on every delivery request; after it G2G refuses the codes.
        if (($request['expired_at'] ?? null) !== null && now()->greaterThan($request['expired_at'])) {
            return $this->locked('Cannot fulfill: order delivery timed out.', 'expired');
        }

        $details = $this->g2g->orderDetails((string) $order->order_id);

        if ($details === null) {
            return $this->locked('Cannot fulfill: G2G could not confirm the order status right now. Try again in a moment.');
        }

        $live = strtolower(trim((string) (
            $details['payload']['order_status'] ?? $details['order_status'] ?? $details['status'] ?? ''
        )));

        return match (true) {
            in_array($live, self::CANCELLED, true) => $this->locked('Cannot fulfill: order cancelled by buyer.', $live),
            in_array($live, self::TIMED_OUT, true) => $this->locked('Cannot fulfill: order delivery timed out.', $live),
            in_array($live, self::DONE, true)      => $this->locked('Cannot fulfill: G2G already shows this order as completed.', $live),
            in_array($live, self::DELIVERABLE, true) => ['ok' => true, 'reason' => null, 'live_status' => $live, 'delivery_id' => (string) $deliveryId],
            default => $this->locked(
                'Cannot fulfill: G2G reports this order as "'.($live !== '' ? $live : 'unknown').'", not as waiting for delivery.',
                $live
            ),
        };
    }

    /**
     * Deliver the supplied codes.
     *
     * @param  string[]  $codes  one per unit ordered
     * @return array{ok: bool, message: string}
     */
    public function push(MarketplaceOrder $order, array $codes, string $by): array
    {
        $codes = array_values(array_filter(array_map('trim', $codes), fn ($c) => $c !== ''));

        $expected = max(1, (int) $order->purchased_qty);

        if (count($codes) !== $expected) {
            return ['ok' => false, 'message' => sprintf('This order needs %d code(s); %d were entered.', $expected, count($codes))];
        }

        $gate = $this->check($order);

        if (! $gate['ok']) {
            return ['ok' => false, 'message' => $gate['reason']];
        }

        if ($order->marketplace === MarketplaceOrder::MARKETPLACE_G2A) {
            return $this->pushG2A($order, $codes, $by, $expected);
        }

        $deliveryId = (string) $gate['delivery_id'];

        // Atomic, so a double click cannot send the codes twice.
        $claimed = MarketplaceOrder::reference($order->marketplace, $order->order_id)
            ->whereNull('g2g_delivery_submitted_at')
            ->update([
                'g2g_delivery_status'       => 'submitting',
                'g2g_delivery_submitted_at' => now(),
                // Kept on the order, so an id recovered from the stored message sticks.
                'g2g_delivery_id'           => $deliveryId,
            ]);

        if ($claimed === 0) {
            return ['ok' => false, 'message' => 'Cannot fulfill: a delivery for this order is already in progress.'];
        }

        $items = array_map(fn (string $c) => DeliveredItem::fromSupplier($c), $codes);

        $this->deliveries->record(
            marketplace: $order->marketplace,
            orderReference: $order->order_id,
            items: $items,
            supplierKey: 'manual',
            supplierReference: 'manual:'.$by,
            productId: null,
        );

        $payload = \App\Models\OrderDelivery::where('marketplace', $order->marketplace)
            ->where('order_reference', $order->order_id)
            ->orderBy('id')
            ->get()
            ->map(fn ($d) => [
                'content'      => $d->delivery_value,
                'content_type' => 'text/plain',
                'reference_id' => G2GDeliverySubmitter::referenceFor($d),
            ])->all();

        try {
            $this->g2g->deliverOrderCodes($order->order_id, $deliveryId, $payload);
        } catch (Throwable $e) {
            MarketplaceOrder::reference($order->marketplace, $order->order_id)->update([
                'g2g_delivery_status'       => 'failed',
                'g2g_delivery_submitted_at' => null,
                'g2g_delivery_error'        => $e->getMessage(),
            ]);

            Log::error('[MANUAL FULFILMENT] G2G rejected the push.', ['order_id' => $order->order_id, 'by' => $by]);

            return ['ok' => false, 'message' => 'G2G did not accept the code: '.$e->getMessage().' Nothing was lost; you can try again.'];
        }

        // Marked purchased so the automatic retry can never buy this order again.
        MarketplaceOrder::reference($order->marketplace, $order->order_id)->update([
            'fulfillment_status'    => 'purchased',
            'fulfillment_supplier'  => 'manual',
            'fulfillment_reference' => 'manual:'.$by,
            'fulfillment_error'     => null,
            'fulfillment_hold_code' => null,
            'fulfillment_held_at'   => null,
            'g2g_delivery_status'   => 'submitted',
            'g2g_delivery_error'    => null,
            'delivered_qty'         => $expected,
        ]);

        Log::info('[MANUAL FULFILMENT] Delivered by hand.', [
            'order_id' => $order->order_id,
            'by'       => $by,
            'items'    => array_map(fn (DeliveredItem $i) => $i->masked(), $items),
        ]);

        try {
            RecordConsumerSaleJob::dispatchAfterCommit($order->order_id, $order->marketplace);
        } catch (Throwable $e) {
            Log::error('[MANUAL FULFILMENT] Consumer sale job dispatch failed (delivery unaffected).', ['order_id' => $order->order_id]);
        }

        return ['ok' => true, 'message' => 'Delivered. The code was sent to G2G and the order is marked delivered.'];
    }

    /**
     * The delivery id for an order: the saved one, or the one in the latest stored
     * order.api_delivery message. Orders that arrived before the id was read from
     * delivery_summary have none saved, but G2G's message is still on file.
     */
    public function deliveryIdFor(MarketplaceOrder $order): ?string
    {
        if (! empty($order->g2g_delivery_id)) {
            return (string) $order->g2g_delivery_id;
        }

        return $this->latestDeliveryRequest($order)['id'] ?? null;
    }

    /**
     * The newest delivery request G2G sent for this order.
     *
     * @return array{id: string, expired_at: ?\Carbon\Carbon}|null
     */
    private function latestDeliveryRequest(MarketplaceOrder $order): ?array
    {
        $events = WebhookEvent::where('marketplace', MarketplaceOrder::MARKETPLACE_G2G)
            ->where('order_id', $order->order_id)
            ->where('event_type', 'order.api_delivery')
            ->orderByDesc('id')
            ->get();

        foreach ($events as $event) {
            $body    = (array) ($event->payload['payload'] ?? $event->payload ?? []);
            $summary = $body['delivery_summary'] ?? null;

            // delivery_summary may be one object or a list of them.
            $candidates = is_array($summary) ? (array_is_list($summary) ? $summary : [$summary]) : [];

            foreach ($candidates as $candidate) {
                if (is_array($candidate) && ! empty($candidate['delivery_id']) && is_scalar($candidate['delivery_id'])) {
                    return [
                        'id'         => trim((string) $candidate['delivery_id']),
                        'expired_at' => $this->parseTime($candidate['expired_at'] ?? null),
                    ];
                }
            }
        }

        return null;
    }

    /** G2G times are epoch milliseconds elsewhere in its messages; accept seconds or text too. */
    private function parseTime(mixed $value): ?\Carbon\Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            if (is_numeric($value)) {
                $n = (float) $value;

                return \Carbon\Carbon::createFromTimestamp($n > 1e11 ? (int) ($n / 1000) : (int) $n);
            }

            return \Carbon\Carbon::parse((string) $value);
        } catch (Throwable) {
            return null;   // unreadable means no lock from it, not a refusal
        }
    }

    /**
     * G2A is pull-based: G2A asks us for an order's keys (GET /order/{id}/inventory)
     * and we never send anything to it. So there is no live G2A status to re-check;
     * the equivalent lock is our own record of G2A's reservation for the order.
     */
    private function checkG2A(MarketplaceOrder $order): array
    {
        if ($order->fulfillment_status === 'purchased') {
            return $this->locked('Cannot fulfill: this order has already been delivered.');
        }

        if ($order->fulfillment_status === 'claimed') {
            return $this->locked('Cannot fulfill: a purchase for this order is already in progress.');
        }

        // Multi-item G2A orders are stored one row per item as "<g2a id>#<index>".
        $g2aOrderId  = preg_replace('/#\d+$/', '', (string) $order->order_id);
        $reservation = \App\Models\G2AReservation::where('g2a_order_id', $g2aOrderId)->first();

        if ($reservation === null) {
            return $this->locked('Cannot fulfill: G2A has not confirmed this order, so there is nothing to deliver.');
        }

        return match ($reservation->status) {
            \App\Models\G2AReservation::STATUS_RELEASED => $this->locked('Cannot fulfill: G2A released this order.', 'released'),
            \App\Models\G2AReservation::STATUS_EXPIRED  => $this->locked('Cannot fulfill: the G2A reservation for this order expired.', 'expired'),
            \App\Models\G2AReservation::STATUS_CONFIRMED => ['ok' => true, 'reason' => null, 'live_status' => 'confirmed'],
            default => $this->locked('Cannot fulfill: G2A has not confirmed this order yet.', (string) $reservation->status),
        };
    }

    /**
     * Save the operator's codes against the order and mark it purchased, so G2A's
     * next inventory poll returns them.
     *
     * The order is claimed first. inventory() re-buys held orders from the supplier
     * on every poll, so without the claim a poll arriving in between could buy the
     * item a second time.
     */
    private function pushG2A(MarketplaceOrder $order, array $codes, string $by, int $expected): array
    {
        $before = ['status' => $order->fulfillment_status, 'claimed' => $order->fulfillment_claimed_at];

        $claimed = MarketplaceOrder::reference($order->marketplace, $order->order_id)
            ->where(fn ($q) => $q->whereNull('fulfillment_status')->orWhereIn('fulfillment_status', ['held', 'unknown']))
            ->update(['fulfillment_status' => 'claimed', 'fulfillment_claimed_at' => now()]);

        if ($claimed === 0) {
            return ['ok' => false, 'message' => 'Cannot fulfill: a purchase for this order is already in progress.'];
        }

        $items = array_map(fn (string $c) => DeliveredItem::fromSupplier($c), $codes);

        try {
            $this->deliveries->record(
                marketplace: $order->marketplace,
                orderReference: $order->order_id,
                items: $items,
                supplierKey: 'manual',
                supplierReference: 'manual:'.$by,
                productId: null,
            );

            $stored = \App\Models\OrderDelivery::where('marketplace', $order->marketplace)
                ->where('order_reference', $order->order_id)->count();

            if ($stored !== $expected) {
                throw new \RuntimeException("Stored {$stored} code(s) but the order needs {$expected}.");
            }
        } catch (Throwable $e) {
            MarketplaceOrder::reference($order->marketplace, $order->order_id)->update([
                'fulfillment_status'     => $before['status'],
                'fulfillment_claimed_at' => $before['claimed'],
            ]);

            Log::error('[MANUAL FULFILMENT] G2A codes could not be saved.', ['order_id' => $order->order_id, 'error' => $e->getMessage()]);

            return ['ok' => false, 'message' => 'The code could not be saved: '.$e->getMessage().' Nothing was changed.'];
        }

        MarketplaceOrder::reference($order->marketplace, $order->order_id)->update([
            'fulfillment_status'    => 'purchased',
            'fulfillment_supplier'  => 'manual',
            'fulfillment_reference' => 'manual:'.$by,
            'fulfillment_error'     => null,
            'fulfillment_hold_code' => null,
            'fulfillment_held_at'   => null,
            'delivered_qty'         => $expected,
        ]);

        Log::info('[MANUAL FULFILMENT] G2A codes saved by hand.', [
            'order_id' => $order->order_id,
            'by'       => $by,
            'items'    => array_map(fn (DeliveredItem $i) => $i->masked(), $items),
        ]);

        return ['ok' => true, 'message' => 'Saved. G2A will receive the code the next time it checks this order.'];
    }

    /** @return array{ok: bool, reason: string, live_status: ?string} */
    private function locked(string $reason, ?string $live = null): array
    {
        return ['ok' => false, 'reason' => $reason, 'live_status' => $live];
    }
}
