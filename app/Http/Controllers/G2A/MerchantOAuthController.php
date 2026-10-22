<?php

namespace App\Http\Controllers\G2A;

use App\Http\Controllers\Controller;
use App\Models\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Issues short-lived access tokens for G2A's own calls into the Merchant API
 * (see G2AReservationService's docblock for that contract).
 *
 * G2A's Merchant API setup screen (confirmed by the client, Oct 2026) asks
 * for a Client ID, a Client Secret and a Token URL -- a standard OAuth2
 * client-credentials exchange. This is that Token URL. Before this existed,
 * G2AMerchantAuth could only check one static pre-shared token
 * (services.g2a.merchant_inbound_token) because the real auth scheme had
 * never been confirmed; that static check is kept only as a manual-testing
 * fallback now that the real one is built.
 *
 * Tokens are opaque and kept in cache, not a database table: they are
 * short-lived and freely re-issued, so nothing of value is lost if the
 * cache is flushed -- G2A simply asks for a new one.
 */
class MerchantOAuthController extends Controller
{
    private const TOKEN_TTL_SECONDS = 3600;

    /** POST /g2a/oauth/token */
    public function issueToken(Request $request): JsonResponse
    {
        $configuredId     = (string) (Settings::credential('g2a_merchant_client_id') ?? config('services.g2a.merchant_client_id'));
        $configuredSecret = (string) (Settings::credential('g2a_merchant_client_secret') ?? config('services.g2a.merchant_client_secret'));

        if ($configuredId === '' || $configuredSecret === '') {
            return response()->json([
                'error'             => 'server_error',
                'error_description' => 'The G2A Merchant API client credentials are not configured.',
            ], 503);
        }

        if ((string) $request->input('grant_type', '') !== 'client_credentials') {
            return response()->json(['error' => 'unsupported_grant_type'], 400);
        }

        [$clientId, $clientSecret] = $this->credentialsFrom($request);

        if ($clientId === '' || $clientSecret === ''
            || ! hash_equals($configuredId, $clientId)
            || ! hash_equals($configuredSecret, $clientSecret)
        ) {
            return response()->json(['error' => 'invalid_client'], 401);
        }

        $token = Str::random(64);
        Cache::put(self::cacheKeyFor($token), true, self::TOKEN_TTL_SECONDS);

        return response()->json([
            'access_token' => $token,
            'token_type'   => 'Bearer',
            'expires_in'   => self::TOKEN_TTL_SECONDS,
        ]);
    }

    /** Where an issued token is recorded, shared with G2AMerchantAuth's own lookup. */
    public static function cacheKeyFor(string $token): string
    {
        return 'g2a_merchant_token:'.hash('sha256', $token);
    }

    /**
     * Client ID/secret via HTTP Basic auth, falling back to the request
     * body -- OAuth2's client-credentials grant allows either, and G2A's
     * own screen does not say which it sends.
     */
    private function credentialsFrom(Request $request): array
    {
        if ($request->getUser() !== null || $request->getPassword() !== null) {
            return [(string) $request->getUser(), (string) $request->getPassword()];
        }

        return [(string) $request->input('client_id', ''), (string) $request->input('client_secret', '')];
    }
}
