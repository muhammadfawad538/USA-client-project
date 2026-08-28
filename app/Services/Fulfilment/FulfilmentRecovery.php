<?php

namespace App\Services\Fulfilment;

use App\Models\MarketplaceOrder;
use App\Models\SyncLog;
use App\Services\Suppliers\Data\DeliveredItem;
use Illuminate\Support\Facades\Log;

/**
 * Getting a stuck order moving again.
 *
 * Every safeguard in the purchase path ends the same way: the order is held, or it
 * is marked unknown, and it waits. Until now nothing could act on either, so the
 * safeguards created a queue with no exit. This is the exit.
 *
 * The distinction that governs everything here is the same one the fulfilment path
 * draws, and it is not a technicality:
 *
 *   held     nothing was bought. Fix the cause, press retry, and it buys normally.
 *   unknown  a supplier went quiet and may already have charged us. There is no safe
 *            automatic answer, so a person decides which of two things happened.
 *
 * An unknown order is never retried by this class. It is resolved, by someone who
 * has looked at the supplier's account, into either "they did charge us" or "they
 * did not" — and only the second releases the order back for a retry.
 */
class FulfilmentRecovery
{
    public function __construct(
        private readonly OrderFulfilment $fulfilment,
        private readonly DeliveryRecorder $deliveries,
    ) {}

    /** Whether this order is in a state a retry can act on. */
    public function canRetry(MarketplaceOrder $order): bool
    {
        return $order->fulfillment_claimed_at === null
            && ! in_array($order->fulfillment_status, ['purchased', 'unknown'], true);
    }

    /**
     * Buy a held order, through the identical path the webhook uses.
     *
     * Rebuilt from what was stored rather than from the original webhook payload,
     * because that payload is long gone by the time anyone presses retry. Every
     * field routing and the preflight need is on the order itself.
     */
    public function retry(MarketplaceOrder $order, ?string $by = null): FulfilmentOutcome
    {
        if (! $this->canRetry($order)) {
            return FulfilmentOutcome::duplicate(
                $order->fulfillment_status === 'unknown'
                    ? 'This order is awaiting reconciliation. Resolve it before retrying, or it may be paid for twice.'
                    : 'This order has already been sent to a supplier.'
            );
        }

        Log::info(sprintf('[FULFILMENT RETRY] %s order %s, by %s.', $order->marketplace, $order->order_id, $by ?? 'system'));

        $outcome = $this->fulfilment->fulfil($order->marketplace, [
            'order_id'          => $order->order_id,
            'product_id'        => $order->product_id,
            'offer_id'          => $order->offer_id,
            'unit_price'        => $order->unit_price,
            'purchased_qty'     => $order->purchased_qty,
            'currency'          => $order->currency,
            'checkout_currency' => $order->checkout_currency,
            'offer_currency'    => $order->offer_currency,
        ]);

        $this->log($order, $outcome->purchasedSuccessfully() ? 'success' : 'failed', sprintf(
            'Retried by %s. %s',
            $by ?? 'system',
            $outcome->message
        ));

        return $outcome;
    }

    /**
     * The supplier did charge us after all.
     *
     * Recorded rather than re-bought. The operator has looked at the supplier's
     * account, found the order, and is entering what it delivered — so the claim
     * stands and the order completes with a real reference against it.
     *
     * @param  array<int, string>  $codes  what the supplier actually delivered
     */
    public function markSettled(
        MarketplaceOrder $order,
        string $supplierKey,
        string $supplierReference,
        array $codes = [],
        ?string $by = null
    ): void {
        // forceFill, not update: the fulfilment columns are deliberately left out of
        // the model's fillable list so nothing reaches them from request input. A
        // plain update() would silently drop every one of these.
        $order->forceFill([
            'fulfillment_status'    => 'purchased',
            'fulfillment_supplier'  => $supplierKey,
            'fulfillment_reference' => $supplierReference,
            'fulfillment_error'     => null,
        ])->save();

        $items = array_values(array_filter(array_map(
            fn ($code) => is_string($code) && trim($code) !== ''
                ? new DeliveredItem(value: trim($code), type: DeliveredItem::TYPE_TEXT_CODE)
                : null,
            $codes
        )));

        if ($items !== []) {
            $this->deliveries->record(
                marketplace: $order->marketplace,
                orderReference: (string) $order->order_id,
                items: $items,
                supplierKey: $supplierKey,
                supplierReference: $supplierReference,
            );
        }

        $this->log($order, 'success', sprintf(
            'Reconciled by %s: %s did charge for this order, reference %s.%s',
            $by ?? 'an operator',
            ucfirst($supplierKey),
            $supplierReference,
            $items === [] ? ' No delivered codes were entered.' : ''
        ));
    }

    /**
     * The supplier did not charge us.
     *
     * Releases the claim so the order can be bought normally. This is the one action
     * that can turn a possible double payment into a real one, so it is deliberately
     * a separate, explicit decision rather than a retry button that guesses.
     */
    public function releaseClaim(MarketplaceOrder $order, string $reason, ?string $by = null): void
    {
        $order->forceFill([
            'fulfillment_status'     => 'held',
            'fulfillment_claimed_at' => null,
            'fulfillment_supplier'   => null,
            'fulfillment_error'      => $reason,
        ])->save();

        $this->log($order, 'success', sprintf(
            'Reconciled by %s: no charge was found at the supplier, so this order was released for another attempt. %s',
            $by ?? 'an operator',
            $reason
        ));
    }

    private function log(MarketplaceOrder $order, string $status, string $message): void
    {
        SyncLog::create([
            'provider'     => $order->fulfillment_supplier ?? $order->marketplace,
            'type'         => 'order_purchase',
            'entity'       => 'MarketplaceOrder',
            'entity_id'    => $order->order_id,
            'status'       => $status,
            'message'      => $message,
            'completed_at' => now(),
        ]);
    }
}
