<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps support staff out of the trading side of the panel.
 *
 * The client asked for support to work in "an authorized and limited access
 * environment": tickets, refunds and replacements, without sight of supplier
 * credentials, pricing or listings. A permissions filter on each screen would put
 * that promise in fifty places and lose it in one of them, so this denies the whole
 * trading side and the support screens opt themselves out.
 *
 * Denying by default is the point. A screen added next month is closed to support
 * until somebody decides otherwise, rather than open until somebody notices.
 */
class SupportStaffAreLimited
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = auth('web')->user();

        if ($user instanceof \App\Models\User && ! $user->canAccessTradingScreens()) {
            return redirect()
                ->route('admin.support.index')
                ->with('error', 'Support accounts can only reach the support queue.');
        }

        return $next($request);
    }
}
