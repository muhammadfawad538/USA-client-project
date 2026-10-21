<?php

namespace App\Http\Middleware;

use App\Http\Controllers\G2A\MerchantOAuthController;
use App\Models\Settings;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates G2A's own inbound calls to the Merchant API (reservation/
 * order/inventory).
 *
 * Two ways in, checked in this order:
 *
 *   1. A token issued by MerchantOAuthController's Token URL -- the real
 *      scheme, confirmed from G2A's own Merchant API setup screen (Client
 *      ID + Client Secret + Token URL, a standard OAuth2 client-credentials
 *      exchange).
 *   2. A static pre-shared token (services.g2a.merchant_inbound_token) --
 *      this engagement's original placeholder, from before that scheme was
 *      confirmed. Kept only for manual testing against this API directly
 *      (e.g. with curl), not as a second thing to hand G2A.
 *
 * An unset token blocks every call outright rather than allowing them
 * through unauthenticated -- the same fail-closed default
 * G2A_LIVE_STORE_WRITES_ENABLED already uses for the outbound side.
 */
class G2AMerchantAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        $oauthConfigured = (Settings::credential('g2a_merchant_client_id') ?? config('services.g2a.merchant_client_id'))
            && (Settings::credential('g2a_merchant_client_secret') ?? config('services.g2a.merchant_client_secret'));
        $staticToken = trim((string) config('services.g2a.merchant_inbound_token'));

        if (! $oauthConfigured && $staticToken === '') {
            return response()->json(['message' => 'G2A Merchant API is not configured.'], 503);
        }

        $given = (string) $request->bearerToken();

        if ($given !== '' && Cache::has(MerchantOAuthController::cacheKeyFor($given))) {
            return $next($request);
        }

        if ($given !== '' && $staticToken !== '' && hash_equals($staticToken, $given)) {
            return $next($request);
        }

        return response()->json(['message' => 'Unauthorized.'], 401);
    }
}
