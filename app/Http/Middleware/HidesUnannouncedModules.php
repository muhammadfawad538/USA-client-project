<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Holds finished work back until it has been walked through with the client.
 *
 * Accounts, basket, support, pre-orders, gift cards, DV Gold and the blog are all
 * built and tested. They are hidden on staging so the client sees them in an update
 * they can follow rather than finding half of them by accident.
 *
 * A 404 rather than a hidden link, because a link removed from a menu is not hidden
 * at all if the URL still answers. Nothing is deleted and no data is touched: the
 * env var reveals the lot again.
 */
class HidesUnannouncedModules
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(config('storefront.preview_modules', true), 404);

        return $next($request);
    }
}
