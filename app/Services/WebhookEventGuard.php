<?php

namespace App\Services;

use App\Models\WebhookEvent;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;

/**
 * Idempotency guard for inbound marketplace webhooks.
 *
 * Marketplaces retry deliveries. Without a guard every retry re-runs the whole
 * order flow, including the supplier purchase, which spends real money twice.
 *
 * Kept marketplace agnostic so the G2A handler in Phase 2b can reuse it as is.
 */
class WebhookEventGuard
{
    /**
     * Record this delivery and take ownership of processing it.
     *
     * Returns the new WebhookEvent when this caller owns the delivery, or null
     * when the delivery has been seen before and must not be processed again.
     *
     * The insert itself is the check. Relying on the unique index rather than a
     * preceding SELECT is what makes this safe when two copies of the same
     * delivery arrive at the same moment.
     */
    public function claim(
        string $marketplace,
        string $eventId,
        ?string $eventType = null,
        ?string $orderId = null,
        ?array $payload = null
    ): ?WebhookEvent {
        try {
            return WebhookEvent::create([
                'marketplace' => $marketplace,
                'event_id'    => $eventId,
                'event_type'  => $eventType,
                'order_id'    => $orderId,
                'status'      => WebhookEvent::STATUS_PROCESSING,
                'payload'     => $payload,
            ]);
        } catch (UniqueConstraintViolationException $e) {
            Log::warning('[IDEMPOTENCY] Duplicate webhook delivery rejected.', [
                'marketplace' => $marketplace,
                'event_id'    => $eventId,
                'order_id'    => $orderId,
            ]);

            return null;
        }
    }

    public function markProcessed(WebhookEvent $event): void
    {
        $event->update([
            'status'       => WebhookEvent::STATUS_PROCESSED,
            'processed_at' => now(),
        ]);
    }

    public function markFailed(WebhookEvent $event, string $error): void
    {
        $event->update([
            'status'       => WebhookEvent::STATUS_FAILED,
            'error'        => $error,
            'processed_at' => now(),
        ]);
    }

    /**
     * Work out a stable identifier for a delivery.
     *
     * Uses the marketplace's own event id when one is present. G2G does not
     * currently send one, so fall back to a hash of the fields that identify the
     * delivery. The signature timestamp is included because a genuine retry of
     * the same delivery replays the same signed timestamp, while a new event
     * carries a new one.
     */
    public static function deriveEventId(array $body, ?string $signatureTimestamp = null): string
    {
        foreach (['event_id', 'id', 'notification_id'] as $key) {
            if (! empty($body[$key]) && is_scalar($body[$key])) {
                return (string) $body[$key];
            }
        }

        $inner = $body['payload'] ?? [];

        return 'derived:'.hash('sha256', implode('|', [
            $body['event_type'] ?? '',
            $inner['order_id'] ?? '',
            $inner['order_status'] ?? '',
            $inner['order_payment_status'] ?? '',
            $signatureTimestamp ?? '',
        ]));
    }
}
