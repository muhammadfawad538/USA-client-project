<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards /verify-2fa and /verify-recovery-code: they only make sense
 * mid-flow, with a customer id already pending verification in the session
 * (set by AccountController::register()/login()). Hitting them cold — a
 * bookmarked link, a reload after the flow already finished — sends the
 * visitor back to the login form rather than at an OTP box with nothing
 * behind it.
 */
class EnsurePendingCustomerTwoFactor
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->session()->has('customer_2fa.customer_id')) {
            return redirect()->route('shop.login');
        }

        return $next($request);
    }
}
