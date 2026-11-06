<?php

namespace App\Services\Fulfilment;

use App\Jobs\RecordConsumerSaleJob;
use App\Models\MarketplaceOrder;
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
        if ($order->marketplace !== MarketplaceOrder::MARKETPLACE_G2G) {
            return $this->locked('Manual delivery is only available for G2G orders at the moment.');
        }

        if ($order->fulfillment_status === 'purchased' || $order->g2g_delivery_status === 'submitted') {
            return $this->locked('Cannot fulfill: this order has already been delivered.');
        }

        if ($order->g2g_delivery_status === 'submitting') {
            return $this->locked('Cannot fulfill: a delivery for this order is already in progress.');
        }

        if (empty($order->g2g_delivery_id)) {
            return $this->locked(
                'Cannot fulfill: G2G has not asked for delivery of this order yet (no delivery id). '
                .'Wait for the order to reach "To Deliver", then try again.'
            );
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
            in_array($live, self::DELIVERABLE, true) => ['ok' => true, 'reason' => null, 'live_status' => $live],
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

        // Atomic, so a double click cannot send the codes twice.
        $claimed = MarketplaceOrder::reference($order->marketplace, $order->order_id)
            ->whereNull('g2g_delivery_submitted_at')
            ->update([
                'g2g_delivery_status'       => 'submitting',
                'g2g_delivery_submitted_at' => now(),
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
                'reference_id' => (string) $d->id,
            ])->all();

        try {
            $this->g2g->deliverOrderCodes($order->order_id, (string) $order->g2g_delivery_id, $payload);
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

    /** @return array{ok: bool, reason: string, live_status: ?string} */
    private function locked(string $reason, ?string $live = null): array
    {
        return ['ok' => false, 'reason' => $reason, 'live_status' => $live];
    }
}
