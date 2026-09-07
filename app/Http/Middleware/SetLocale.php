<?php

namespace App\Http\Middleware;

use App\Services\Storefront\StorefrontVisitor;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

/**
 * Applies the storefront visitor's chosen (or guessed) language to the app for
 * this request, so every __() call and the paginator resolve in it. Scoped to the
 * `shop.` route group only — the admin panel is not part of this and stays English.
 */
class SetLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        App::setLocale(app(StorefrontVisitor::class)->locale());

        return $next($request);
    }
}
