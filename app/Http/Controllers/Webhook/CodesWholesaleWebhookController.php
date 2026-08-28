<?php

namespace App\Http\Controllers\Webhook;

use App\Http\Controllers\Controller;
use App\Models\SupplierProductOffer;
use App\Models\SyncLog;
use App\Services\AdminAlertService;
use App\Services\WebhookEventGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * CodesWholesale risk postback listener.
 *
 * The plan is explicit that this is part of the integration and not optional:
 * CodesWholesale calls us when the risk profile of a product or supplier changes,
 * and the affected SKU must stop being sold until someone has looked at it.
 *
 * Pausing is automatic; un-pausing is not. Re-enabling a SKU that a supplier has
 * just flagged should be a decision someone makes, so this only ever closes the
 * gate.
 */
class CodesWholesaleWebhookController extends Controller
{
    public function __construct(
        private readonly WebhookEventGuard $webhookGuard,
        private readonly AdminAlertService $alerts,
    ) {
    }

    public function handleRiskNotification(Request $request): JsonResponse
    {
        Log::info('========== CODESWHOLESALE RISK POSTBACK ==========');

        if (! $this->signatureIsValid($request)) {
            Log::error('[CW POSTBACK] Rejected: signature did not match.');
            $this->log('failed', 'Security alert: unauthorised CodesWholesale postback blocked.', $request->all());

            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 401);
        }

        $payload = $request->all();
        $sku     = (string) ($payload['productId'] ?? $payload['product_id'] ?? '');
        $detail  = (string) ($payload['message'] ?? $payload['riskLevel'] ?? $payload['status'] ?? 'No detail supplied.');

        if ($sku === '') {
            // Nothing actionable, but acknowledge so the sender stops retrying.
            Log::warning('[CW POSTBACK] No product id in payload; nothing to pause.', $payload);
            $this->log('failed', 'CodesWholesale postback carried no product id.', $payload);

            return response()->json(['status' => 'success', 'message' => 'Acknowledged, no action taken'], 200);
        }

        // Same idempotency guard as the G2G webhook. A repeated postback should not
        // stack up duplicate alerts for one risk change.
        $eventId = WebhookEventGuard::deriveEventId($payload, $request->header('x-cw-timestamp'));
        $event   = $this->webhookGuard->claim('codeswholesale', $eventId, 'risk.notification', $sku, $payload);

        if ($event === null) {
            Log::warning("[CW POSTBACK] Duplicate risk notification for {$sku} ignored.");

            return response()->json(['status' => 'success', 'message' => 'Duplicate event ignored'], 200);
        }

        $paused = $this->pauseOffer($sku, $detail);

        $this->alerts->supplierRiskNotification('codeswholesale', $sku, $detail, [
            'offers_paused' => $paused,
            'payload'       => $payload,
        ]);

        $this->webhookGuard->markProcessed($event);

        $this->log('success', sprintf(
            'Risk notification for SKU %s. %d offer(s) paused pending review. %s',
            $sku,
            $paused,
            $detail
        ), $payload);

        Log::info("[CW POSTBACK] Paused {$paused} offer(s) for SKU {$sku}.");

        return response()->json(['status' => 'success', 'message' => 'Risk notification processed'], 200);
    }

    /**
     * Take the SKU out of circulation.
     *
     * The offer is paused rather than deleted: order history refers to it, and the
     * routable() scope already excludes paused offers, so this is enough to stop it
     * being sold or listed anywhere.
     */
    private function pauseOffer(string $sku, string $detail): int
    {
        return SupplierProductOffer::where('supplier_key', 'codeswholesale')
            ->where('supplier_sku', $sku)
            ->update([
                'is_paused'     => true,
                'paused_reason' => 'CodesWholesale risk notification: '.mb_substr($detail, 0, 200),
            ]);
    }

    /**
     * Verify the postback came from CodesWholesale.
     *
     * When no secret is configured the postback is refused rather than trusted.
     * An endpoint that pauses products on request is not something to leave open,
     * and silently accepting anything would be worse than not having the listener.
     */
    private function signatureIsValid(Request $request): bool
    {
        $secret = (string) config('services.codeswholesale.postback_secret');

        if ($secret === '') {
            Log::error('[CW POSTBACK] No postback secret configured; refusing the request.');

            return false;
        }

        $signature = (string) ($request->header('x-cw-signature') ?? '');

        if ($signature === '') {
            return false;
        }

        $expected = hash_hmac('sha256', $request->getContent(), $secret);

        return hash_equals($expected, $signature);
    }

    private function log(string $status, string $message, ?array $payload = null): void
    {
        SyncLog::create([
            'provider'     => 'codeswholesale',
            'type'         => 'webhook',
            'entity'       => 'RiskNotification',
            'status'       => $status,
            'message'      => $message,
            'payload'      => $payload,
            'started_at'   => now(),
            'completed_at' => now(),
        ]);
    }
}
