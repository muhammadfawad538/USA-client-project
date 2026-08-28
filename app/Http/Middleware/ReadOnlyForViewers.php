<?php

namespace App\Http\Middleware;

use App\Services\ReviewMode;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Stops a viewer changing anything.
 *
 * Built so the client can review the platform before signing off Phase 2a without
 * being able to place an order, edit a price or delete a record. Hiding the buttons
 * would not be enough — the routes are still there, and a stray form post or a
 * bookmarked URL would go straight through.
 *
 * Denies by default. Anything that is not a plain read is refused unless it appears
 * in the short allow list below, so a mutating route added next month is blocked
 * without anyone remembering to come back here. That is the whole point: the safe
 * direction has to be the one that needs no maintenance.
 */
class ReadOnlyForViewers
{
    /** Methods that cannot change anything. */
    private const READ_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    /**
     * Non-GET routes a viewer may still use.
     *
     * The data endpoints are the DataTables feeds, which the tables post to for
     * paging and searching. They only read. Logout is here because someone who
     * cannot sign out is worse than useless.
     */
    private const ALLOWED = [
        'admin.logout',
        'admin.g2g.listings.data',
        'admin.g2g.listings.index',
        'admin.g2g.offers.data',
        'admin.g2g.offers.index',
        'admin.orders.data',
        'admin.orders.index',
        'admin.products.data',
        'admin.products.index',
        'admin.suppliers.data',
        'admin.suppliers.index',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = auth()->user();

        if (! $user || ! $user->isViewer()) {
            return $next($request);
        }

        // The single switch that hands the environment over. Read-only while the
        // client is reviewing, full access once the build is signed off, without
        // touching the account or redeploying.
        if (! ReviewMode::isReadOnly()) {
            return $next($request);
        }

        if (in_array($request->method(), self::READ_METHODS, true)) {
            return $next($request);
        }

        if (in_array($request->route()?->getName(), self::ALLOWED, true)) {
            return $next($request);
        }

        Log::info('[VIEWER] Blocked a write attempt.', [
            'user'   => $user->email,
            'route'  => $request->route()?->getName(),
            'method' => $request->method(),
        ]);

        $message = 'Your account has view-only access, so this change was not made.';

        // Most of the admin panel talks to itself over AJAX and expects JSON. A
        // redirect there is swallowed and looks like the action silently worked.
        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['status' => false, 'message' => $message], 403);
        }

        return back()->with('error', $message);
    }
}
