<?php

namespace App\Http\Controllers\Admin;

use App\Helpers\DataTableHelper;
use App\Helpers\Helper;
use App\Http\Controllers\Controller;
use App\Jobs\ProcessG2GOrdersSync;
use App\Models\MarketplaceOrder;
use App\Models\G2GProductMapping;
use App\Models\SyncLog;
use App\Services\Fulfilment\FulfilmentRecovery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Yajra\DataTables\Facades\DataTables;

class G2GOrdersController extends Controller
{
    public function index()
    {
        $isRunning = SyncLog::where('provider', 'g2g')
            ->where('entity', 'order_sync')
            ->where('status', 'running')
            ->exists();

        return view('admin.g2g-orders.index', compact('isRunning'));
    }

    public function data(Request $request)
    {
        $query = MarketplaceOrder::query()->latest();

        if ($request->filled('status')) {
            $query->where('order_status', $request->status);
        }

        // The orders waiting on a person, which is the reason to open this screen.
        if ($request->filled('fulfillment')) {
            $request->fulfillment === 'attention'
                ? $query->whereIn('fulfillment_status', ['held', 'unknown'])
                : $query->where('fulfillment_status', $request->fulfillment);
        }

        DataTableHelper::applyDateFilter($query, $request);

        return DataTables::eloquent($query)
            ->addIndexColumn()
            ->editColumn('created_at', function ($row) {
                return DataTableHelper::formatDateTime($row->created_at);
            })
            ->editColumn('order_status', function ($row) {
                return Helper::renderG2GBadge($row->order_status);
            })
            // Which marketplace the order came from. The list is no longer G2G-only,
            // so an order that does not say where it is from is ambiguous.
            ->addColumn('marketplace', function ($row) {
                return '<span class="badge bg-light-primary text-primary px-2 py-1 rounded">'
                    .e($row->marketplaceLabel()).'</span>';
            })
            ->addColumn('quantities', function ($row) {
                return '<div class="lh-sm">
                        <small class="text-muted d-block">Purchased: <b class="text-dark font-monospace">'.$row->purchased_qty.'</b></small>
                        <small class="text-muted d-block">Delivered: <b class="text-success font-monospace">'.$row->delivered_qty.'</b></small>
                    </div>';
            })
            ->editColumn('financials', function ($row) {
                $retailPrice = (float) $row->unit_price;
                $purchasedQty = (int) ($row->purchased_qty ?? 1);
                $totalRetail = $row->amount;

                $productMapping = G2GProductMapping::where('g2g_product_id', $row->product_id)->first();

                $supplierCost = 0.00;
                $markup = '0';

                if ($productMapping) {
                    $supplierCost = (float) ($productMapping->supplier_cost ?? 0.00);
                    $markup = $productMapping->markup_percentage_stored ?? '0';
                }

                if ($supplierCost == 0.00 && $markup != '0' && $markup != 'Custom') {
                    $supplierCost = $retailPrice / (1 + ((float) $markup / 100));
                }

                $totalCost = $supplierCost * $purchasedQty;

                // An order whose currency the marketplace never stated is shown as
                // unknown rather than as a bare number. A figure with no currency
                // beside it reads as "our" currency and is exactly how the
                // over-reporting the client raised went unnoticed.
                $currencyLabel = $row->currency
                    ? e($row->currency)
                    : '<span class="badge bg-light-danger text-danger px-1.5 py-0.5 rounded" title="The marketplace did not state a currency for this order.">Currency unknown</span>';

                return '<div class="lh-sm">
                        <span class="fw-bold text-dark font-monospace d-block" style="font-size:0.9rem;">
                            '.$currencyLabel.' '.number_format($totalRetail, 2).'
                        </span>

                        <small class="text-muted text-xs font-monospace d-block">
                            Cost: '.number_format($totalCost, 2).'
                        </small>

                        <span class="badge bg-light-success text-success px-1.5 py-0.5 rounded mt-1" style="font-size:0.65rem; font-weight:600;">
                            Markup: +'.$markup.'%
                        </span>
                    </div>';
            })
            /*
             * How the purchase side of this order went, which was not shown at all.
             * Held and unknown orders are the ones waiting on a person, and until
             * now nothing on this screen said so.
             */
            ->addColumn('fulfillment', function ($row) {
                [$label, $class] = match ($row->fulfillment_status) {
                    'purchased' => ['Purchased', 'badge-available'],
                    'claimed'   => ['In progress', 'badge-pending'],
                    'held'      => ['Held', 'badge-unavailable'],
                    'unknown'   => ['Needs reconciling', 'badge-unavailable'],
                    default     => ['Not started', 'badge-pending'],
                };

                $html = '<div class="lh-sm"><span class="custom-badge '.$class.'">'.$label.'</span>';

                if ($row->fulfillment_supplier) {
                    $html .= '<small class="text-muted d-block mt-1">'.e(ucfirst($row->fulfillment_supplier)).'</small>';
                }

                if ($row->fulfillment_error) {
                    $html .= '<small class="text-danger d-block mt-1" style="font-size:0.7rem;">'
                        .e(\Illuminate\Support\Str::limit($row->fulfillment_error, 90)).'</small>';
                }

                return $html.'</div>';
            })
            ->addColumn('action', function ($row) {
                return '
                <div class="action-buttons text-center d-flex gap-1 justify-content-center">
                    <a href="'.route('admin.g2g.orders.view', $row->id).'"
                        class="action-btn view-btn d-inline-flex align-items-center justify-content-center bg-light border text-primary rounded-3"
                        style="width:32px; height:32px;" title="View Details">
                        <i class="ti ti-eye fs-5"></i>
                    </a>'
                    .($row->fulfillment_status === 'held'
                        ? '<button type="button" class="action-btn retry-order d-inline-flex align-items-center justify-content-center bg-light border text-success rounded-3"
                             style="width:32px; height:32px;" data-id="'.$row->id.'" title="Retry this purchase">
                             <i class="ti ti-refresh fs-5"></i>
                           </button>'
                        : '')
                    .($row->fulfillment_status === 'unknown'
                        ? '<button type="button" class="action-btn reconcile-order d-inline-flex align-items-center justify-content-center bg-light border text-warning rounded-3"
                             style="width:32px; height:32px;" data-id="'.$row->id.'" data-supplier="'.e((string) $row->fulfillment_supplier).'" title="Reconcile with the supplier">
                             <i class="ti ti-alert-triangle fs-5"></i>
                           </button>'
                        : '')
                .'</div>';
            })
            ->rawColumns(['order_status', 'marketplace', 'quantities', 'financials', 'fulfillment', 'action', 'created_at'])
            ->make(true);
    }

    public function view($id)
    {
        $order = MarketplaceOrder::findOrFail($id);

        return view('admin.g2g-orders.view', compact('order'));
    }

    /**
     * Buy a held order that could not be bought the first time.
     *
     * Runs the identical path the webhook does, so every safeguard applies again.
     * Held orders carry no fulfilment claim, which is what makes this safe: nothing
     * was bought the first time round.
     */
    public function retry(Request $request, FulfilmentRecovery $recovery, $id): JsonResponse
    {
        $order = MarketplaceOrder::findOrFail($id);

        $outcome = $recovery->retry($order, $request->user()?->email);

        return response()->json([
            'status'  => $outcome->purchasedSuccessfully() ? 'success' : 'error',
            'message' => $outcome->message,
        ], $outcome->purchasedSuccessfully() ? 200 : 422);
    }

    /**
     * Settle an order whose supplier went quiet.
     *
     * Two answers, and only a person who has looked at the supplier's account can
     * give either. "Charged" records what was delivered and closes the order.
     * "Not charged" releases the claim so it can be bought again — which is the one
     * action here that could turn a possible double payment into a real one, so it
     * is never inferred.
     */
    public function reconcile(Request $request, FulfilmentRecovery $recovery, $id): JsonResponse
    {
        $order = MarketplaceOrder::findOrFail($id);

        $validated = $request->validate([
            'outcome'            => 'required|in:charged,not_charged',
            'supplier_key'       => 'required_if:outcome,charged|nullable|string|max:32',
            'supplier_reference' => 'required_if:outcome,charged|nullable|string|max:191',
            'codes'              => 'nullable|string',
            'reason'             => 'required_if:outcome,not_charged|nullable|string|max:500',
        ]);

        if ($validated['outcome'] === 'charged') {
            $recovery->markSettled(
                $order,
                $validated['supplier_key'] ?: (string) $order->fulfillment_supplier,
                $validated['supplier_reference'],
                array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', (string) ($validated['codes'] ?? '')))),
                $request->user()?->email,
            );

            return response()->json(['status' => 'success', 'message' => 'Recorded as purchased and closed.']);
        }

        $recovery->releaseClaim($order, $validated['reason'], $request->user()?->email);

        return response()->json([
            'status'  => 'success',
            'message' => 'Released. The order can now be retried.',
        ]);
    }

    public function importOrders()
    {
        try {
            $running = SyncLog::where('provider', 'g2g')
                ->where('entity', 'order_sync')
                ->where('status', 'running')
                ->exists();

            if ($running) {
                return response()->json(['status' => false, 'message' => 'Orders synchronization engine is already actively running.'], 400);
            }

            ProcessG2GOrdersSync::dispatch();

            return response()->json(['status' => true, 'message' => 'G2G Orders synchronization pipeline started successfully in background.']);
        } catch (\Throwable $e) {
            Log::error('Orders Sync Dispatch Error: '.$e->getMessage());

            return response()->json(['status' => false, 'message' => 'Failed to initialize background pipeline.'], 500);
        }
    }
}
