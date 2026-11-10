<?php

namespace App\Services\Fulfilment;

use App\Jobs\RecordConsumerSaleJob;
use App\Models\MarketplaceOrder;
use App\Models\OrderDelivery;
use App\Services\G2GService;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Handing an order's purchased codes to G2G once it asks for them.
 *
 * G2G's `order.api_delivery` webhook is the ask; this is the answer. Two things
 * have to be true before anything is sent: the order was actually bought from a
 * supplier, and we have codes recorded for it. Neither is assumed -- an
 * `order.api_delivery` webhook can in principle arrive before the purchase has
 * finished, so this reuses FulfilmentRecovery rather than duplicating the purchase
 * path, exactly as the admin "retry" button does.
 *
 * Submission itself is claimed the same way the purchase is: an atomic UPDATE on
 * g2g_delivery_submitted_at, so two overlapping deliveries of the same webhook
 * cannot both POST the codes to G2G. Unlike the supplier purchase, a failed
 * submission is not a financial double-spend risk -- resending the same codes is
 * safe -- so the claim is released on failure and a later webhook can try again.
 */
class G2GDeliverySubmitter
{
    public function __construct(
        private readonly FulfilmentRecovery $recovery,
        private readonly G2GService $g2g,
    ) {}

    public function submit(MarketplaceOrder $order, ?string $deliveryId): DeliverySubmissionOutcome
    {
        $deliveryId = trim((string) $deliveryId);

        if ($deliveryId === '') {
            return DeliverySubmissionOutcome::notReady('The webhook did not include a delivery_id, so nothing could be submitted.');
        }

        if ($order->g2g_delivery_status === 'submitted') {
            return DeliverySubmissionOutcome::duplicate('Codes were already submitted to G2G for this order.');
        }

        if ($this->recovery->canRetry($order)) {
            $this->recovery->retry($order);
            $order->refresh();
        }

        if ($order->fulfillment_status !== 'purchased') {
            return DeliverySubmissionOutcome::notReady(sprintf(
                'Order is not purchased yet (fulfilment status: %s), so no codes can be submitted.',
                $order->fulfillment_status ?? 'not started'
            ));
        }

        $deliveries = $order->deliveries()->orderBy('id')->get();

        if ($deliveries->isEmpty()) {
            return DeliverySubmissionOutcome::notReady('Order is purchased but no delivered codes are recorded yet.');
        }

        // Backstop: ensure recorded delivery count matches ordered quantity
        // After quantity PR merge: this is the check the quantity PR sets
        $purchasedQuantity = (int) ($order->purchased_qty ?? 0);
        $recordedCount = $deliveries->count();

        if ($recordedCount !== $purchasedQuantity) {
            // Case B backstop: supplier charged but delivered wrong quantity
            // Set status to unknown with QUANTITY_MISMATCH, preserve existing held_at
            // Keep the claim (fulfillment_claimed_at) so no retry path exists
            $heldAt = $order->fulfillment_held_at ?? now();

            MarketplaceOrder::reference($order->marketplace, $order->order_id)->update([
                'fulfillment_status'     => 'unknown',
                'fulfillment_error'      => 'Delivered count ('.$recordedCount.') does not match ordered quantity ('.$purchasedQuantity.')',
                'fulfillment_hold_code'  => 'QUANTITY_MISMATCH',
                'fulfillment_held_at'    => $heldAt,
                'g2g_delivery_error'     => 'Delivered count ('.$recordedCount.') does not match ordered quantity ('.$purchasedQuantity.')',
            ]);

            Log::critical('[G2G DELIVERY BACKSTOP] Quantity mismatch - delivery blocked.', [
                'order_id'         => $order->order_id,
                'purchased_qty'    => $purchasedQuantity,
                'recorded_count'   => $recordedCount,
            ]);

            // Use notReady to indicate this needs human reconciliation, not a retry
            return DeliverySubmissionOutcome::notReady('Delivered count ('.$recordedCount.') does not match ordered quantity ('.$purchasedQuantity.'). Order set to unknown for reconciliation.');
        }

        $codes = $deliveries->map(fn (OrderDelivery $delivery) => [
            'content'      => $delivery->deliveredText(),
            'content_type' => 'text/plain',
            // G2G shows this as the "Upload reference". The supplier's serial when it
            // gave one, so the buyer and seller can match the card; else our own id.
            'reference_id' => self::referenceFor($delivery),
        ])->all();

        $claimed = MarketplaceOrder::reference($order->marketplace, $order->order_id)
            ->whereNull('g2g_delivery_submitted_at')
            ->update([
                'g2g_delivery_status'       => 'submitting',
                'g2g_delivery_submitted_at' => now(),
                'g2g_delivery_id'           => $deliveryId,
            ]);

        if ($claimed === 0) {
            return DeliverySubmissionOutcome::duplicate('Another request already claimed submitting this order\'s codes.');
        }

        try {
            $this->g2g->deliverOrderCodes($order->order_id, $deliveryId, $codes);
        } catch (Throwable $e) {
            Log::error('[G2G DELIVERY] Submission failed, claim released for retry.', [
                'order_id'    => $order->order_id,
                'delivery_id' => $deliveryId,
                'error'       => $e->getMessage(),
            ]);

            MarketplaceOrder::reference($order->marketplace, $order->order_id)->update([
                'g2g_delivery_status'       => 'failed',
                'g2g_delivery_submitted_at' => null,
                'g2g_delivery_error'        => $e->getMessage(),
            ]);

            return DeliverySubmissionOutcome::failed('Failed to submit codes to G2G: '.$e->getMessage());
        }

        MarketplaceOrder::reference($order->marketplace, $order->order_id)->update([
            'g2g_delivery_status' => 'submitted',
            'g2g_delivery_error'  => null,
            'delivered_qty'       => $purchasedQuantity,
        ]);

        Log::info('[G2G DELIVERY] Submitted '.count($codes).' code(s) to G2G.', [
            'order_id'    => $order->order_id,
            'delivery_id' => $deliveryId,
        ]);

        // Dispatch consumer sale recording job after delivery state is saved
        // Rule 1: Runs after delivery state saved, wrapped so exception only logged
        try {
            RecordConsumerSaleJob::dispatchAfterCommit($order->order_id, $order->marketplace);
        } catch (Throwable $e) {
            Log::error('[G2G DELIVERY] Consumer sale job dispatch failed (delivery unaffected).', [
                'order_id' => $order->order_id,
                'error'    => $e->getMessage(),
            ]);
        }

        return DeliverySubmissionOutcome::submitted(sprintf('Submitted %d code(s) to G2G.', count($codes)));
    }

    /** The supplier's serial when recorded, otherwise the delivery's own id. */
    public static function referenceFor(OrderDelivery $delivery): string
    {
        $serial = trim((string) (($delivery->delivery_meta ?? [])['serial'] ?? ''));

        return $serial !== '' ? $serial : (string) $delivery->id;
    }
}
