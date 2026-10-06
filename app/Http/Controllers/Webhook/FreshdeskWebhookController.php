<?php

namespace App\Http\Controllers\Webhook;

use App\Http\Controllers\Controller;
use App\Models\SupportTicket;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Freshdesk automation postback: an agent replies in Freshdesk, and that reply
 * is mirrored onto the matching local ticket so the customer sees it on the
 * storefront ticket page.
 *
 * We never stored the Freshdesk ticket id locally (see SupportController::
 * syncToFreshdesk), so the only thing tying an incoming payload back to a
 * local SupportTicket is the "DV-XXXXXXXX" reference — sent to Freshdesk as a
 * ticket tag when the ticket was created, and matched back out of the tags
 * (falling back to the subject) here.
 */
class FreshdeskWebhookController extends Controller
{
    public function handle(Request $request): JsonResponse
    {
        $payload = $request->all();

        Log::info('Freshdesk webhook received:', $payload);

        if (! $this->secretIsValid($request)) {
            Log::error('[Freshdesk webhook] Rejected: missing or invalid shared secret.');

            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 401);
        }

        $reference = $this->extractReference($payload);

        if ($reference === null) {
            Log::warning('[Freshdesk webhook] No DV- reference found in payload; nothing to attach.', $payload);

            return response()->json(['status' => 'success', 'message' => 'Acknowledged, no matching ticket'], 200);
        }

        $ticket = SupportTicket::where('reference', $reference)->first();

        if ($ticket === null) {
            Log::warning("[Freshdesk webhook] No local ticket found for reference {$reference}.");

            return response()->json(['status' => 'success', 'message' => 'Acknowledged, ticket not found'], 200);
        }

        $body = (string) ($payload['reply_body']
            ?? $payload['latest_public_comment']
            ?? $payload['description']
            ?? $payload['body']
            ?? '');

        if (trim($body) === '') {
            Log::warning("[Freshdesk webhook] Empty reply body for ticket {$reference}; nothing saved.");

            return response()->json(['status' => 'success', 'message' => 'Acknowledged, empty body'], 200);
        }

        $ticket->messages()->create([
            'agent_name'  => $payload['agent_name'] ?? 'DigVault Support',
            'body'        => $body,
            'is_internal' => false,
        ]);

        // Mirrors the same reopen-on-reply rule SupportController::reply uses for a
        // customer reply, the other direction: an agent answering should not leave
        // the ticket sitting in a resolved state.
        if ($ticket->status !== SupportTicket::STATUS_RESOLVED) {
            $ticket->update(['status' => SupportTicket::STATUS_WAITING]);
        }

        Log::info("[Freshdesk webhook] Reply saved to local ticket {$reference}.");

        return response()->json(['status' => 'success', 'message' => 'Reply saved'], 200);
    }

    /**
     * Freshdesk's automation webhook has no built-in request signing, so this is a
     * static shared secret sent as a custom header from the automation rule itself
     * (see the setup instructions). Refused outright when unconfigured, the same
     * way the CodesWholesale postback refuses rather than trusting an open endpoint.
     */
    private function secretIsValid(Request $request): bool
    {
        $expected = (string) config('services.freshdesk.webhook_secret');

        if ($expected === '') {
            Log::error('[Freshdesk webhook] No webhook secret configured; refusing the request.');

            return false;
        }

        $provided = (string) ($request->header('x-freshdesk-webhook-secret') ?? '');

        return $provided !== '' && hash_equals($expected, $provided);
    }

    private function extractReference(array $payload): ?string
    {
        $candidates = [];

        $tags = $payload['ticket_tags'] ?? $payload['tags'] ?? null;
        if (is_string($tags)) {
            $candidates[] = $tags;
        } elseif (is_array($tags)) {
            $candidates[] = implode(' ', $tags);
        }

        $candidates[] = (string) ($payload['ticket_subject'] ?? $payload['subject'] ?? '');

        foreach ($candidates as $text) {
            if (preg_match('/DV-[A-Z0-9]{8}/', strtoupper($text), $matches)) {
                return $matches[0];
            }
        }

        return null;
    }
}
