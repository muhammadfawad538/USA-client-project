<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Services\Invoicing\InvoiceRecorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Invoices — plan Phase 2a Step 7, with the NZD tax reporting the client asked for.
 *
 * Totals are summed from the stored NZD figures rather than converted on the fly,
 * so a total produced today still matches the same total produced next month.
 */
class InvoicesController extends Controller
{
    public function index(Request $request): View
    {
        $filters = [
            'type'   => $request->query('type', 'all'),
            'source' => $request->query('source', 'all'),
            'from'   => $request->query('from'),
            'to'     => $request->query('to'),
        ];

        $query = Invoice::query()
            ->when($filters['type'] !== 'all', fn ($q) => $q->where('type', $filters['type']))
            ->when($filters['source'] !== 'all', fn ($q) => $q->where('source', $filters['source']))
            ->when($filters['from'], fn ($q) => $q->where('issued_at', '>=', $filters['from']))
            ->when($filters['to'], fn ($q) => $q->where('issued_at', '<=', $filters['to'].' 23:59:59'));

        // Totals reflect the current filter, so a date range gives that period's
        // figures rather than the all-time ones.
        $totals = (clone $query)
            ->selectRaw('type, SUM(amount_nzd) AS nzd, COUNT(*) AS n')
            ->groupBy('type')
            ->get()
            ->keyBy('type');

        $expenses = collect([
            Invoice::TYPE_SUPPLIER_PURCHASE,
            Invoice::TYPE_WALLET_TOPUP,
            Invoice::TYPE_MARKETPLACE_FEE,
        ])
            ->sum(fn ($t) => (float) ($totals[$t]->nzd ?? 0));

        $sales = (float) ($totals[Invoice::TYPE_CONSUMER]->nzd ?? 0);

        return view('admin.invoices.index', [
            'invoices'    => $query->orderByDesc('issued_at')->paginate(30)->withQueryString(),
            'filters'     => $filters,
            'sources'     => Invoice::select('source')->distinct()->pluck('source'),
            'expensesNzd' => $expenses,
            'salesNzd'    => $sales,
            'unconverted' => (clone $query)->missingConversion()->count(),
            'fxSource'    => config('services.tax_fx.source_name', 'RBNZ'),
        ]);
    }

    /**
     * Fill in NZD figures for invoices recorded when no rate was available.
     *
     * Uses today's published rate, which is not the rate that applied on the
     * invoice date — so this is for closing gaps, not the normal path.
     */
    public function backfill(InvoiceRecorder $recorder): JsonResponse
    {
        $filled = $recorder->backfillMissingConversions();

        return response()->json([
            'status'  => true,
            'message' => $filled === 0
                ? 'Nothing to convert — every invoice already has an NZD figure.'
                : sprintf('Converted %d invoice(s) using the latest published rate.', $filled),
        ]);
    }
}
