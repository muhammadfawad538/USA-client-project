<?php

namespace App\Http\Controllers\Webhook;

use App\Http\Controllers\Controller;
use App\Models\MarketplaceOrder;
use App\Models\Settings;
use App\Models\SupplierBalanceRecord;
use App\Models\SyncLog;
use App\Services\AdminAlertService;
use App\Services\Fulfilment\DeliveryRecorder;
use App\Services\Fulfilment\FulfilmentOutcome;
use App\Services\Fulfilment\G2GDeliverySubmitter;
use App\Services\Fulfilment\OrderFulfilment;
use App\Services\Marketplaces\MarketplaceCurrency;
use App\Services\G2GService;
use App\Services\WebhookEventGuard;
use App\Services\Invoicing\InvoiceRecorder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use App\Events\G2GOrderNotificationEvent;
use \App\Helpers\Helper;
use Illuminate\Support\Facades\DB;

class G2GWebhookController extends Controller
{
    /**
     * Which marketplace this controller speaks for.
     *
     * Named once rather than repeated, because everything the order path stores is
     * now keyed by it. G2A gets its own controller with its own constant and its own
     * signature check, writing into the same `marketplace_orders` table — not a
     * second order system.
     */
    private const MARKETPLACE = MarketplaceOrder::MARKETPLACE_G2G;

    protected G2GService $g2gService;
    protected WebhookEventGuard $webhookGuard;
    protected AdminAlertService $alerts;
    protected DeliveryRecorder $deliveries;
    protected OrderFulfilment $fulfilment;
    protected G2GDeliverySubmitter $deliverySubmitter;
    protected InvoiceRecorder $invoiceRecorder;

    public function __construct(
        G2GService $g2gService,
        WebhookEventGuard $webhookGuard,
        AdminAlertService $alerts,
        DeliveryRecorder $deliveries,
        OrderFulfilment $fulfilment,
        G2GDeliverySubmitter $deliverySubmitter,
        InvoiceRecorder $invoiceRecorder
    ) {
        $this->g2gService = $g2gService;
        $this->webhookGuard = $webhookGuard;
        $this->alerts = $alerts;
        $this->deliveries = $deliveries;
        $this->fulfilment = $fulfilment;
        $this->deliverySubmitter = $deliverySubmitter;
        $this->invoiceRecorder = $invoiceRecorder;
    }

    public function handleWebhook(Request $request)
    {
        $startTime = now();
        Log::info('========== NEW G2G WEBHOOK RECEIVED ==========');
        
        $g2gSignature = $request->header('g2g-signature');
        $g2gTimestamp = $request->header('g2g-timestamp');
        
        $secretToken = Settings::getByKey('g2g_webhook_secret', '');
        $webhookUrl = Settings::getByKey('g2g_webhook_path', '');

        // 1. Missing Configuration Log
        if (empty($secretToken) || empty($webhookUrl)) {
            Log::error('[STEP 1 FAIL] Webhook configuration is missing.');
            // 'entity' is NOT NULL on sync_logs, so passing null here threw a
            // QueryException and the log line was never written.
            $this->logToSync('g2g', 'webhook', 'G2GWebhook', null, 'failed', 'System configuration (G2G Secret Key or Webhook URL) is missing. Please check your settings.', $startTime);
            return response()->json(['status' => 'error', 'message' => 'Internal Server Error'], 500);
        }

        $payload = $request->all();
        $userId = $payload['payload']['seller_id'] ?? '';
        $canonicalString = $webhookUrl.$userId.$g2gTimestamp;
        $computedSignature = hash_hmac('sha256', $canonicalString, $secretToken);

        // 2. Unauthorized / Invalid Signature Log
        if (! $g2gSignature || ! hash_equals($computedSignature, $g2gSignature)) {
            Log::error('[STEP 1 FAIL] Unauthorized request. HMAC Signature Mismatch.');
            $this->logToSync('g2g', 'webhook', 'G2GWebhook', null, 'failed', 'Security alert: Unauthorized webhook attempt blocked. The security signature did not match.', $startTime, $payload);
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 401);
        }

        $eventType = $payload['event_type'] ?? '';
        Log::info("[STEP 1 SUCCESS] Signature verified successfully. Event Type: {$eventType}");

        // 3. Idempotency guard. G2G retries deliveries, and every retry used to
        // re-run the whole flow including the Relograde purchase. Claiming the
        // delivery here means a repeat is answered with 200 and nothing else.
        $incomingOrderId = $payload['payload']['order_id'] ?? null;
        $eventId = WebhookEventGuard::deriveEventId($payload, $g2gTimestamp);
        $webhookEvent = $this->webhookGuard->claim('g2g', $eventId, $eventType, $incomingOrderId, $payload);

        if ($webhookEvent === null) {
            Log::warning("[IDEMPOTENT SKIP] Duplicate delivery for order {$incomingOrderId} ignored.");
            $this->logToSync('g2g', 'webhook', 'MarketplaceOrder', $incomingOrderId, 'success', 'Duplicate webhook delivery received and safely ignored. No repeat purchase was made.', $startTime);

            return response()->json(['status' => 'success', 'message' => 'Duplicate event ignored'], 200);
        }

        try {
            switch ($eventType) {
                case 'order.created':
                    $this->processOrderCreated($payload['payload'] ?? [], $startTime);
                    break;
                case 'order.confirmed':
                    // G2G's own event description: "Buyer has made the payment and
                    // payment is confirmed." order.created fires earlier, before
                    // payment -- buying from a supplier on that event spent money
                    // on orders that were never actually paid for. This is the
                    // correct, and only, trigger for a supplier purchase.
                    $this->processOrderConfirmed($payload['payload'] ?? [], $startTime);
                    break;
                case 'order.api_delivery':
                    $this->processApiDelivery($payload['payload'] ?? [], $startTime);
                    break;
                default:
                    Log::info("[INFO] Event is {$eventType}. Updating DB only.");
                    $this->processOrderStatusUpdate($payload['payload'] ?? [], $eventType, $startTime);
                    // Pass the actual order status from payload for cancelled/refunded check
                    $actualOrderStatus = $payload['payload']['order_status'] ?? $eventType;
                    try {
                        $this->maybeFlagInvoiceReview($incomingOrderId, $actualOrderStatus);
                    } catch (\Throwable $e) {
                        Log::warning('[CONSUMER SALE FLAG] Failed to flag invoice for review (wrapped).', [
                            'order_id' => $incomingOrderId,
                            'error'    => $e->getMessage(),
                        ]);
                    }
                    break;
            }

            $this->webhookGuard->markProcessed($webhookEvent);
        } catch (\Throwable $e) {
            // Record the failure against the delivery, then let it surface. The row
            // stays behind so the same delivery is never silently retried into a
            // second purchase.
            $this->webhookGuard->markFailed($webhookEvent, $e->getMessage());
            Log::error('[WEBHOOK FAIL] Unhandled error while processing G2G webhook: '.$e->getMessage());
            $this->logToSync('g2g', 'webhook', 'MarketplaceOrder', $incomingOrderId, 'failed', 'Webhook processing failed: '.$e->getMessage(), $startTime);

            return response()->json(['status' => 'error', 'message' => 'Webhook processing failed'], 500);
        }

        Log::info('========== WEBHOOK PROCESS COMPLETED ==========');
        return response()->json(['status' => 'success', 'message' => 'Webhook processed successfully'], 200);
    }

    protected function processOrderCreated(array $orderData, $startTime)
    {
        Log::info('[STEP 2] processOrderCreated initialized.');

        if (empty($orderData)) return;

        $orderId = $orderData['order_id'] ?? null;
        $sellerStoreName = null;

        try {
            $storeProfile = $this->g2gService->storeProfile();
            if (! empty($storeProfile['payload']['store_name'])) {
                $sellerStoreName = $storeProfile['payload']['store_name'];
            }
        } catch (\Exception $e) {}

        try {
            Log::info("[STEP 3] Saving G2G Order ID: {$orderId} to local database.");
            $order = MarketplaceOrder::updateOrCreate(
                // Matched on the marketplace too. An order id identifies an order
                // only within the marketplace that issued it, so without this a G2A
                // order sharing a reference would overwrite the G2G one.
                ['marketplace' => self::MARKETPLACE, 'order_id' => $orderId],
                [
                    'seller_store_name' => $sellerStoreName ?? ($orderData['seller_store_name'] ?? null),
                    'seller_id' => $orderData['seller_id'] ?? null,
                    'buyer_id' => $orderData['buyer_id'] ?? null,
                    'order_status' => $orderData['order_status'] ?? 'pending',
                    'order_payment_status' => $orderData['order_payment_status'] ?? null,
                    'amount' => $orderData['amount'] ?? 0,
                    'unit_price' => $orderData['unit_price'] ?? 0,
                    // What the buyer actually paid in. Recorded from the marketplace
                    // and never substituted: this used to fall back to 'USD', so an
                    // AUD sale was stored as USD and every figure derived from it —
                    // including the NZD on its invoice — was wrong.
                    'currency'            => $this->resolveOrderCurrency($orderData),
                    'checkout_currency'   => $orderData['checkout_currency'] ?? null,
                    'offer_currency'      => $orderData['offer_currency'] ?? null,
                    'currency_unresolved' => $this->resolveOrderCurrency($orderData) === null,
                    'purchased_qty' => $orderData['purchased_qty'] ?? 0,
                    'product_id' => $orderData['product_id'] ?? null,
                    'offer_id' => $orderData['offer_id'] ?? null,
                    'api_created_at' => isset($orderData['order_created_at']) ? date('Y-m-d H:i:s', $orderData['order_created_at'] / 1000) : null,
                    'api_updated_at' => isset($orderData['order_created_at']) ? date('Y-m-d H:i:s', $orderData['order_created_at'] / 1000) : null,
                ]
            );

            // 3. Log Local Order Creation
            //
            // No supplier purchase here. order.created means a buyer placed the
            // order, not that they paid for it (G2G's own event description) --
            // buying on this event spent money on orders nobody had actually paid
            // for yet. The purchase happens in processOrderConfirmed() instead,
            // the one event G2G describes as "payment is confirmed".
            $this->logToSync('g2g', 'webhook', 'MarketplaceOrder', $orderId, 'success', "New G2G order received and saved to database successfully.", $startTime);

            Log::info("[STEP 9] Dispatching WebSockets/Notifications to frontend.");
            $notificationData = Helper::g2gNotificationConfig($orderData['order_status'] ?? 'order.created', $orderId, 'created', $orderData);
            $notificationData['relograde_balances'] = $this->recordedBalances();
            event(new G2GOrderNotificationEvent($notificationData));

        } catch (\Exception $e) {
            Log::error('Failed to process G2G order creation flow: '.$e->getMessage());
            $this->logToSync('relograde', 'webhook', 'Relograde', $orderId, 'failed', "System error while saving Relograde order: " . $e->getMessage(), $startTime);
        }
    }

    /**
     * Payment has been confirmed -- the actual trigger for a supplier purchase.
     *
     * Falls back to processOrderCreated() first when the local order does not
     * exist yet, covering an order.confirmed that arrives before (or instead
     * of, if one delivery was ever lost) its own order.created -- the same
     * "create if missing" fallback processOrderStatusUpdate() already used for
     * every other status event.
     */
    protected function processOrderConfirmed(array $orderData, $startTime)
    {
        if (empty($orderData)) return;

        $orderId = $orderData['order_id'] ?? null;
        $order = MarketplaceOrder::reference(self::MARKETPLACE, $orderId)->first();

        if (! $order) {
            $this->processOrderCreated($orderData, $startTime);
            $order = MarketplaceOrder::reference(self::MARKETPLACE, $orderId)->first();
        } else {
            $order->update([
                'order_status' => $orderData['order_status'] ?? $order->order_status,
                'order_payment_status' => $orderData['order_payment_status'] ?? $order->order_payment_status,
                'api_updated_at' => now(),
            ]);
        }

        // Not mass-assignable (see MarketplaceOrder's own cast comment) --
        // this is the one place allowed to say payment is confirmed, never
        // request input. FulfilmentRecovery::canRetry() reads this so the
        // manual "Retry" button cannot buy from a supplier for an order
        // that was only ever saved, not actually paid for.
        if ($order !== null && $order->payment_confirmed_at === null) {
            $order->forceFill(['payment_confirmed_at' => now()])->save();
        }

        $this->logToSync('g2g', 'webhook', 'MarketplaceOrder', $orderId, 'success', "G2G order confirmed as paid. Routing it to a supplier...", $startTime);

        Log::info("[STEP 4] Payment confirmed for order {$orderId}. Routing it to a supplier...");
        $this->processSupplierOrder($orderData, $startTime);

        $notificationData = Helper::g2gNotificationConfig($orderData['order_status'] ?? 'order.confirmed', $orderId, 'order.confirmed', $orderData);
        $notificationData['relograde_balances'] = $this->recordedBalances();
        event(new G2GOrderNotificationEvent($notificationData));
    }

    protected function processOrderStatusUpdate(array $orderData, $eventLabel, $startTime)
    {
        if (empty($orderData)) return;
        $orderId = $orderData['order_id'] ?? null;

        // No order_id means there's no order to update or create
        if ($orderId === null) {
            return;
        }

        try {
            $order = MarketplaceOrder::reference(self::MARKETPLACE, $orderId)->first();
            if ($order) {
                $order->update([
                    'order_status' => $orderData['order_status'] ?? $order->order_status,
                    'order_payment_status' => $orderData['order_payment_status'] ?? $order->order_payment_status,
                    'api_updated_at' => now(),
                ]);
                
                // 4. Log Status Update
                $this->logToSync('g2g', 'webhook', 'MarketplaceOrder', $orderId, 'success', "G2G order status updated to '{$eventLabel}' successfully.", $startTime);
            } else {
                $this->processOrderCreated($orderData, $startTime);
            }

            $notificationData = Helper::g2gNotificationConfig($orderData['order_status'] ?? '', $orderId, $eventLabel, $orderData);
            $notificationData['relograde_balances'] = $this->recordedBalances();
            event(new G2GOrderNotificationEvent($notificationData));
        } catch (\Exception $e) {
            Log::error("Failed to update G2G order status in database: ".$e->getMessage());
            $this->logToSync('g2g', 'webhook', 'MarketplaceOrder', $orderId, 'failed', "Failed to update G2G order status due to a system error.", $startTime);
        }
    }

    /**
     * G2G is asking for the purchased codes.
     *
     * Everything that decides whether the order was actually bought, and every claim
     * that stops the codes going out twice, lives in G2GDeliverySubmitter -- this
     * only resolves which local order the webhook refers to and turns the outcome
     * into a sync log entry, the same shape processSupplierOrder() already uses for
     * the purchase step.
     */
    /**
     * Where G2G puts the delivery id.
     *
     * Live order.api_delivery messages carry no top-level delivery_id; per G2G's docs
     * it is inside delivery_summary. Reading only the top level meant no order ever
     * had a delivery id, so no code could be sent to G2G. A top-level value is still
     * accepted, and delivery_summary may be an object or a list.
     */
    private function extractDeliveryId(array $orderData): ?string
    {
        if (isset($orderData['delivery_id']) && is_scalar($orderData['delivery_id']) && trim((string) $orderData['delivery_id']) !== '') {
            return trim((string) $orderData['delivery_id']);
        }

        $found = null;

        if (is_array($orderData['delivery_summary'] ?? null)) {
            array_walk_recursive($orderData['delivery_summary'], function ($value, $key) use (&$found) {
                if ($found === null && $key === 'delivery_id' && is_scalar($value) && trim((string) $value) !== '') {
                    $found = trim((string) $value);
                }
            });
        }

        return $found;
    }

    protected function processApiDelivery(array $orderData, $startTime): void
    {
        $orderId = $orderData['order_id'] ?? null;
        $deliveryId = $this->extractDeliveryId($orderData);

        if (empty($orderId)) {
            Log::warning('[STEP 5b] order.api_delivery webhook carried no order_id.');
            return;
        }

        Log::info("[STEP 5b] G2G requested delivery for order {$orderId} (delivery_id: {$deliveryId}).");

        $order = MarketplaceOrder::reference(self::MARKETPLACE, $orderId)->first();

        if (! $order) {
            Log::error("[STEP 5b FAIL] order.api_delivery received for unknown order {$orderId}.");
            $this->logToSync('g2g', 'webhook', 'MarketplaceOrder', $orderId, 'failed', 'G2G asked for delivery of an order we have no local record of.', $startTime);
            return;
        }

        // Same field the status-update path keeps current, so the order list does
        // not go stale just because this event took a different branch.
        if (! empty($orderData['order_status'])) {
            $order->update(['order_status' => $orderData['order_status'], 'api_updated_at' => now()]);
        }

        // Keep G2G's delivery id even if the order was never bought. It is the only
        // handle G2G accepts codes against, so an operator delivering a held order
        // by hand needs it. Only recorded once submission has not already started.
        if (! empty($deliveryId) && $order->g2g_delivery_status !== 'submitted') {
            MarketplaceOrder::reference(self::MARKETPLACE, $orderId)->update(['g2g_delivery_id' => $deliveryId]);
            $order->refresh();
        }

        try {
            $outcome = $this->deliverySubmitter->submit($order, $deliveryId);
        } catch (\Throwable $e) {
            Log::error('[STEP 5b FAIL] Unhandled error submitting codes to G2G: '.$e->getMessage());
            $this->logToSync('g2g', 'order_delivery', 'MarketplaceOrder', $orderId, 'failed', 'System error while submitting codes to G2G: '.$e->getMessage(), $startTime);
            return;
        }

        $this->logToSync(
            'g2g',
            'order_delivery',
            'MarketplaceOrder',
            $orderId,
            $outcome->successful() ? 'success' : 'failed',
            $outcome->message,
            $startTime
        );

        $notificationData = Helper::g2gNotificationConfig($orderData['order_status'] ?? 'order.api_delivery', $orderId, 'order.api_delivery', $orderData);
        event(new G2GOrderNotificationEvent($notificationData));
    }

    /**
     * Buy the order from a supplier.
     *
     * Every check, the claim and the routing live in OrderFulfilment, so this and the
     * operator's retry button run the identical path. All that happens here is
     * translating the outcome into the sync log an operator reads.
     */
    protected function processSupplierOrder(array $orderData, $startTime)
    {
        $orderId = $orderData['order_id'] ?? null;

        Log::info("[STEP 5] Fulfilling order {$orderId}.");

        $outcome = $this->fulfilment->fulfil(self::MARKETPLACE, $orderData);

        // G2G's order.api_delivery can arrive while the purchase is still running;
        // that request was then answered "not purchased yet" and never repeated, so
        // the bought code was never sent. Its delivery id is saved on arrival, so
        // send now that the purchase has finished. Claimed atomically inside
        // submit(), so it cannot double-send if the webhook comes again.
        if ($outcome->state === FulfilmentOutcome::PURCHASED && ! empty($orderId)) {
            try {
                $fresh = MarketplaceOrder::reference(self::MARKETPLACE, $orderId)->first();

                if ($fresh && ! empty($fresh->g2g_delivery_id) && $fresh->g2g_delivery_status !== 'submitted') {
                    $submitted = $this->deliverySubmitter->submit($fresh, $fresh->g2g_delivery_id);
                    $this->logToSync('g2g', 'order_delivery', 'MarketplaceOrder', $orderId, $submitted->successful() ? 'success' : 'failed', $submitted->message, $startTime);
                }
            } catch (\Throwable $e) {
                Log::error('[STEP 5 FAIL] Could not send codes to G2G after purchase: '.$e->getMessage());
            }
        }

        $status = match ($outcome->state) {
            FulfilmentOutcome::PURCHASED, FulfilmentOutcome::DUPLICATE => 'success',
            default                                                    => 'failed',
        };

        $this->logToSync(
            $outcome->supplierKey ?? 'supplier',
            'order_purchase',
            'MarketplaceOrder',
            $orderId,
            $status,
            $outcome->message,
            $startTime,
            ['attempts' => $outcome->attempts],
            1,
            $outcome->purchasedSuccessfully() ? 1 : 0,
            $status === 'failed' ? 1 : 0,
            $outcome->product?->slug
        );
    }

    /**
     * Wallet balances for the dashboard's live panel, from what was last recorded.
     *
     * This used to call Relograde's API on every webhook, purely to decorate a
     * websocket notification. It sat on the order path, so a slow or unreachable
     * supplier delayed the response to a marketplace that retries anything it
     * considers timed out — a live call to decorate a UI is not worth that risk.
     *
     * The hourly balance check keeps these rows fresh, and every supplier appears
     * rather than only Relograde.
     */
    private function recordedBalances(): array
    {
        return SupplierBalanceRecord::query()
            ->orderBy('supplier_key')
            ->get()
            ->map(fn ($balance) => [
                'supplier'    => $balance->supplier_key,
                'currency'    => strtoupper((string) $balance->currency),
                'totalAmount' => (string) $balance->amount,
                'checked_at'  => $balance->checked_at?->toDateTimeString(),
            ])
            ->all();
    }


    /**
     * Work out what currency an order was actually paid in.
     *
     * Checks the marketplace's own fields in order of authority and returns null
     * when none of them say. Null means "we do not know" and is handled as such —
     * it is never quietly replaced with a default, because a wrong currency
     * propagates into the supplier purchase, the profit figure and the NZD on the
     * invoice, and over-reports income.
     */
    private function resolveOrderCurrency(array $orderData): ?string
    {
        return MarketplaceCurrency::resolve($orderData);
    }




    /**
     * Flag a Consumer Sale invoice as needs_review when its order becomes
     * cancelled or refunded. Called from processOrderStatusUpdate and
     * ProcessG2GOrdersSync. Wrapped in try/catch so it never breaks
     * order processing.
     *
     * @param ?string $orderId The order ID, or null to no-op
     * @param string  $orderStatus The order status from the webhook (e.g., 'order.cancelled', 'order.refunded', 'cancelled', 'refunded')
     */
    private function maybeFlagInvoiceReview(?string $orderId, string $orderStatus): void
    {
        if ($orderId === null) {
            return;
        }

        $status = strtolower($orderStatus);
        // Match both 'order.cancelled'/'order.refunded' (full event-style) and 'cancelled'/'refunded' (bare status)
        if (! in_array($status, ['order.cancelled', 'order.refunded', 'cancelled', 'refunded'], true)) {
            return;
        }

        // Normalize reason to bare status for storage
        $reason = str_replace('order.', '', $status);

        try {
            $this->invoiceRecorder->flagNeedsReview(
                self::MARKETPLACE,
                $orderId,
                $reason
            );
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('[CONSUMER SALE FLAG] Failed to flag invoice for review.', [
                'order_id' => $orderId,
                'error'    => $e->getMessage(),
            ]);
        }
    }

    /**
     * Helper method to insert standard logs into SyncLog table.
     */
    private function logToSync($provider, $type, $entity, $entityId, $status, $message, $startedAt, $payload = null, $total = 0, $created = 0, $failed = 0, $refSlug = null)
    {
        SyncLog::create([
            'provider'       => $provider,
            'type'           => $type,
            'entity'         => $entity,
            'entity_id'      => $entityId,
            'reference_slug' => $refSlug,
            'total_count'    => $total,
            'created_count'  => $created,
            'failed_count'   => $failed,
            'status'         => $status,
            'message'        => $message,
            'payload'        => $payload,
            'started_at'     => $startedAt,
            'completed_at'   => now(),
        ]);
    }
    
    private function extractApiError($response)
    {
        // If error message is in data array
        if (isset($response['data']['message']) && is_string($response['data']['message'])) {
            return $response['data']['message'];
        }
        
        // If error is in body string
        if (isset($response['body']) && is_string($response['body'])) {
            $decoded = json_decode($response['body'], true);
            if (isset($decoded['message'])) {
                return $decoded['message'];
            }
            return $response['body'];
        }
        
        return "Unknown API Error. Status Code: " . ($response['status'] ?? 'N/A');
    }
}