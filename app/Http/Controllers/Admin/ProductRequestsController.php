<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ProductRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * What customers asked for and we did not have.
 *
 * A request form nobody reads is just a way of ignoring people politely, so this
 * exists alongside it. Open requests first, because those are the ones that still
 * need somebody to do something.
 */
class ProductRequestsController extends Controller
{
    public function index(Request $request): View
    {
        $status = $request->query('status');

        $requests = ProductRequest::query()
            ->when($status && in_array($status, ProductRequest::STATUSES, true),
                fn ($q) => $q->where('status', $status))
            /*
             * Open requests first. Written as a CASE rather than MySQL's FIELD(),
             * which SQLite does not have: the tests run on SQLite and the servers on
             * MariaDB, so a MySQL-only function makes a screen that cannot be tested
             * until it breaks in front of somebody.
             */
            ->orderByRaw("CASE status
                WHEN 'new' THEN 1
                WHEN 'sourcing' THEN 2
                WHEN 'added' THEN 3
                ELSE 4 END")
            ->latest()
            ->paginate(25)
            ->withQueryString();

        return view('admin.product-requests.index', [
            'requests' => $requests,
            'status'   => $status,
            'counts'   => ProductRequest::selectRaw('status, count(*) c')
                ->groupBy('status')->pluck('c', 'status')->all(),
        ]);
    }

    public function update(Request $request, ProductRequest $productRequest): JsonResponse
    {
        $data = $request->validate([
            'status'     => ['required', 'string', 'in:'.implode(',', ProductRequest::STATUSES)],
            'staff_note' => ['nullable', 'string', 'max:1000'],
        ]);

        $productRequest->update($data);

        return response()->json(['success' => true, 'status' => $productRequest->statusLabel()]);
    }
}
