<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Services\Invoicing\InvoiceRecorder;
use App\Services\Invoicing\TaxFxService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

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
            // TaxFxService::sourceName() is the one place that decides this --
            // it derives an honest name from the feed itself when none is set
            // explicitly. A raw config() lookup here previously fell back to
            // a hardcoded "RBNZ", which could claim that authority even when
            // the feed is not actually RBNZ -- precisely what sourceName()
            // exists to prevent elsewhere.
            'fxSource'    => app(TaxFxService::class)->sourceName(),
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

    /**
     * Stream the stored document to the browser -- "download to the
     * dashboard" (the plan's own requirement) means this app's own copy,
     * admin-gated, not a link to the supplier that may since have expired.
     */
    public function download(Invoice $invoice): StreamedResponse
    {
        abort_if($invoice->file_path === null, 404, 'No file has been downloaded for this invoice yet.');
        abort_unless(Storage::disk('local')->exists($invoice->file_path), 404, 'The stored file is missing.');

        return Storage::disk('local')->download(
            $invoice->file_path,
            $invoice->source.'-'.$invoice->external_id.'.'.pathinfo($invoice->file_path, PATHINFO_EXTENSION)
        );
    }

    /**
     * Retry fetching a PENDING or FAILED invoice's own document -- a supplier
     * that was slow to publish it, or a transient fetch failure, resolves the
     * same way the plan's "poll and download when available" asks for.
     */
    public function retryDownload(Invoice $invoice, InvoiceRecorder $recorder): JsonResponse
    {
        if ($invoice->download_url === null) {
            return response()->json(['status' => false, 'message' => 'This invoice has no document link to fetch.']);
        }

        if ($invoice->file_path !== null) {
            return response()->json(['status' => false, 'message' => 'This invoice is already downloaded.']);
        }

        $ok = $recorder->downloadFile($invoice);

        return response()->json([
            'status'  => $ok,
            'message' => $ok ? 'Downloaded.' : 'Could not fetch the document yet. Try again shortly.',
        ]);
    }

    /**
     * Record an invoice by hand, for the cases that genuinely have no API to
     * poll -- confirmed, not assumed: G2A's own official API documentation
     * states plainly "our API is not integrated with the billing services...
     * to receive bill or invoice please get in touch with our Seller Support
     * team"; G2G's commission arrives as a monthly email (G2GService has no
     * invoice method at all). A wallet top-up is likewise something an
     * operator does, not something every supplier reports back as an
     * "invoice." This is the honest way those get into the books, rather
     * than inventing a connector call against an endpoint nobody has
     * confirmed exists.
     *
     * An optional uploaded document (the G2A Seller Support reply, the G2G
     * email's attachment) is attached the same way a fetched one would be --
     * see attachUploadedFile()'s own docblock.
     */
    public function storeManual(Request $request, InvoiceRecorder $recorder): RedirectResponse
    {
        $validated = $request->validate([
            'type'            => 'required|in:'.implode(',', [
                Invoice::TYPE_WALLET_TOPUP,
                Invoice::TYPE_MARKETPLACE_FEE,
                Invoice::TYPE_CONSUMER,
                Invoice::TYPE_SUPPLIER_PURCHASE,
            ]),
            'source'          => 'required|string|max:32',
            'external_id'     => 'required|string|max:191',
            'amount'          => 'required|numeric|min:0',
            'currency'        => 'nullable|string|max:10',
            'issued_at'       => 'required|date',
            'order_reference' => 'nullable|string|max:191',
            'document'        => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:10240',
        ]);

        $issuedAt = Carbon::parse($validated['issued_at']);
        $meta = ['manually_recorded' => true, 'recorded_by' => $request->user()?->email];

        $invoice = match ($validated['type']) {
            Invoice::TYPE_WALLET_TOPUP => $recorder->walletTopUp(
                $validated['source'], $validated['external_id'], (float) $validated['amount'],
                $validated['currency'] ?? null, $issuedAt, $meta
            ),
            Invoice::TYPE_MARKETPLACE_FEE => $recorder->marketplaceFee(
                $validated['source'], $validated['external_id'], (float) $validated['amount'],
                $validated['currency'] ?? null, $issuedAt, $validated['order_reference'] ?? null, $meta
            ),
            Invoice::TYPE_CONSUMER => $recorder->consumerSale(
                $validated['source'], $validated['external_id'], (float) $validated['amount'],
                $validated['currency'] ?? null, $issuedAt, $validated['order_reference'] ?? null, $meta
            ),
            Invoice::TYPE_SUPPLIER_PURCHASE => $recorder->supplierPurchase(
                $validated['source'], $validated['external_id'], (float) $validated['amount'],
                $validated['currency'] ?? null, $issuedAt, $validated['order_reference'] ?? null, $meta
            ),
        };

        if ($request->hasFile('document')) {
            $recorder->attachUploadedFile($invoice, $request->file('document'));
        }

        return redirect()->back()->with('success', 'Invoice recorded.');
    }

    /**
     * Remove a recorded invoice -- asked for after manual-entry testing
     * turned up no way to undo a mistaken or test record. Removes its
     * stored document too, if one was attached/fetched, so nothing is left
     * behind in storage once the record naming it is gone.
     */
    public function destroy(Invoice $invoice): RedirectResponse
    {
        if ($invoice->file_path !== null && Storage::disk('local')->exists($invoice->file_path)) {
            Storage::disk('local')->delete($invoice->file_path);
        }

        $invoice->delete();

        return redirect()->back()->with('success', 'Invoice removed.');
    }
}
