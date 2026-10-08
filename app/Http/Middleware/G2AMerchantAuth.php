<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates G2A's own inbound calls to the Merchant API (reservation/
 * order/inventory) -- see config('services.g2a.merchant_inbound_token')'s
 * own docblock for why this is a plain bearer token rather than whatever
 * scheme G2A's real "Token URL" integration actually uses: that scheme was
 * never confirmed, so a swappable placeholder sits here instead of a guess
 * wired directly into every route.
 *
 * An unset token blocks every call outright rather than allowing them
 * through unauthenticated -- the same fail-closed default
 * G2A_LIVE_STORE_WRITES_ENABLED already uses for the outbound side.
 */
class G2AMerchantAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        $configured = trim((string) config('services.g2a.merchant_inbound_token'));

        if ($configured === '') {
            return response()->json(['message' => 'G2A Merchant API is not configured.'], 503);
        }

        $given = (string) $request->bearerToken();

        if ($given === '' || ! hash_equals($configured, $given)) {
            return response()->json(['message' => 'Unauthorized.'], 401);
        }

        return $next($request);
    }
}
