<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Never let a table endpoint be asked for the whole catalogue.
 *
 * These endpoints hand their query to DataTables, which pages it only when the
 * request says how many rows it wants. A request without `length` therefore
 * serialises every matching row: on staging that meant twenty-two thousand
 * products, which exhausted PHP's memory and returned a 500, so the table showed
 * nothing at all.
 *
 * The client-side fix was to ask for server-side paging. This is the other half,
 * and the half that actually holds: a stale cached script, a bookmarked URL or
 * anything else hitting the endpoint by hand still cannot bring the site down. A
 * missing page size is treated as a small first page rather than as "all of it".
 */
class EnsureDataTablePaging
{
    /** What an unspecified page size means. */
    private const DEFAULT_LENGTH = 25;

    /** The largest page anything may ask for in one request. */
    private const MAX_LENGTH = 500;

    public function handle(Request $request, Closure $next): Response
    {
        $length = $request->input('length');

        // -1 is DataTables for "everything", which is the case this exists to stop.
        if ($length === null || $length === '' || (int) $length < 1) {
            if ($length !== null && (int) $length === -1) {
                Log::info('[DATATABLE] A request asked for every row; served a bounded page instead.', [
                    'path' => $request->path(),
                ]);
            }

            $request->merge(['length' => self::DEFAULT_LENGTH]);
        } elseif ((int) $length > self::MAX_LENGTH) {
            $request->merge(['length' => self::MAX_LENGTH]);
        }

        if ($request->input('start') === null) {
            $request->merge(['start' => 0]);
        }

        // Yajra needs a draw counter to answer at all; a hand-made request often
        // lacks one.
        if ($request->input('draw') === null) {
            $request->merge(['draw' => 1]);
        }

        return $next($request);
    }
}
