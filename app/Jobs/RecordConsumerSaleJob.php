<?php

namespace App\Jobs;

use App\Models\MarketplaceOrder;
use App\Services\Invoicing\InvoiceRecorder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Records a consumer sale invoice after G2G accepts a delivery.
 *
 * Runs after the delivery state is saved so it never blocks or breaks the
 * delivery. Any exception is only logged.
 */
class RecordConsumerSaleJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(
        public readonly string $orderId,
        public readonly string $marketplace = MarketplaceOrder::MARKETPLACE_G2G,
    ) {}

    public function handle(InvoiceRecorder $recorder): void
    {
        $order = MarketplaceOrder::reference($this->marketplace, $this->orderId)->first();

        if (! $order) {
            Log::warning('[CONSUMER SALE] Order not found for recording.', [
                'marketplace' => $this->marketplace,
                'order_id'    => $this->orderId,
            ]);

            return;
        }

        // Rule 3: Never record for held orders, quantity mismatch, rejected deliveries
        if ($order->fulfillment_status === 'held' || $order->fulfillment_status === 'unknown') {
            if ($order->fulfillment_hold_code === 'QUANTITY_MISMATCH') {
                Log::info('[CONSUMER SALE] Skipped: order has QUANTITY_MISMATCH hold.', [
                    'order_id' => $this->orderId,
                ]);
                return;
            }
            Log::info('[CONSUMER SALE] Skipped: order is not purchased.', [
                'order_id'          => $this->orderId,
                'fulfillment_status' => $order->fulfillment_status,
            ]);
            return;
        }

        if ($order->g2g_delivery_status !== 'submitted') {
            Log::info('[CONSUMER SALE] Skipped: delivery was not submitted to G2G.', [
                'order_id'            => $this->orderId,
                'g2g_delivery_status' => $order->g2g_delivery_status,
            ]);
            return;
        }

        // Rule 2: If currency is unresolved/null, do not record; log warning
        if ($order->currency === null || $order->currency === '') {
            Log::warning('[CONSUMER SALE] Skipped: order currency is unresolved.', [
                'order_id' => $this->orderId,
                'currency' => $order->currency,
            ]);
            return;
        }

        // Quantity backstop: delivered_qty must equal purchased_qty
        // After quantity PR merge, delivered_qty is set by G2GDeliverySubmitter on successful submission
        if ((int) $order->delivered_qty !== (int) $order->purchased_qty) {
            Log::info('[CONSUMER SALE] Skipped: delivered_qty does not match purchased_qty.', [
                'order_id'       => $this->orderId,
                'purchased_qty'  => $order->purchased_qty,
                'delivered_qty'  => $order->delivered_qty,
            ]);
            return;
        }

        // Rule 4 (rephrased): If invoice already exists for (source, external_id), skip — never overwrite amount, currency, issued_at
        $existing = \App\Models\Invoice::where('source', $this->marketplace)
            ->where('external_id', (string) $this->orderId)
            ->where('type', \App\Models\Invoice::TYPE_CONSUMER)
            ->first();

        if ($existing) {
            // Item 2: If amount differs from marketplace, flag for review but keep original amount
            $marketplaceAmount = (float) $order->amount;
            if ((float) $existing->amount !== $marketplaceAmount) {
                Log::warning('[CONSUMER SALE] Existing invoice amount differs from marketplace amount; flagged for review.', [
                    'order_id'           => $this->orderId,
                    'invoice_id'         => $existing->id,
                    'existing_amount'    => $existing->amount,
                    'marketplace_amount' => $marketplaceAmount,
                    'currency'           => $existing->currency,
                ]);
                $existing->update([
                    'needs_review'  => true,
                    'review_reason' => 'amount_diff',
                ]);
            } else {
                Log::info('[CONSUMER SALE] Skipped: invoice already exists for this order.', [
                    'order_id'     => $this->orderId,
                    'invoice_id'   => $existing->id,
                    'amount'       => $existing->amount,
                    'currency'     => $existing->currency,
                    'issued_at'    => $existing->issued_at?->toIso8601String(),
                ]);
            }
            return;
        }

        try {
            $amount = (float) $order->amount;
            $currency = strtoupper(trim((string) $order->currency));
            $issuedAt = $order->g2g_delivery_submitted_at ? \Illuminate\Support\Carbon::parse($order->g2g_delivery_submitted_at) : now();

            // Item 3: Save marketplace_fee and fee_rate only when present (nullable, never 0)
            // MarketplaceOrder has commission_fee and commission_fee_rate (decimal:2 casts, default 0.00)
            // Treat 0.00 as "not present" and save null
            $marketplaceFee = ($order->commission_fee !== null && $order->commission_fee != 0.00) ? (float) $order->commission_fee : null;
            $feeRate = ($order->commission_fee_rate !== null && $order->commission_fee_rate != 0.00) ? (float) $order->commission_fee_rate : null;

            $recorder->consumerSale(
                marketplace: $this->marketplace,
                externalId: (string) $this->orderId,
                amount: $amount,
                currency: $currency,
                issuedAt: $issuedAt,
                orderReference: (string) $this->orderId,
                marketplaceFee: $marketplaceFee,
                feeRate: $feeRate,
                meta: ['recorded_by' => 'RecordConsumerSaleJob', 'marketplace' => $this->marketplace]
            );

            Log::info('[CONSUMER SALE] Recorded consumer sale invoice.', [
                'order_id'  => $this->orderId,
                'amount'    => $amount,
                'currency'  => $currency,
                'issued_at' => $issuedAt->toIso8601String(),
            ]);
        } catch (Throwable $e) {
            // Rule 1: Recording must NEVER affect delivery. Only log.
            Log::error('[CONSUMER SALE] Failed to record consumer sale (delivery unaffected).', [
                'order_id' => $this->orderId,
                'error'    => $e->getMessage(),
            ]);
        }
    }
}