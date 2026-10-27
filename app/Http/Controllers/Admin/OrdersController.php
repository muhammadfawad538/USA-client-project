<?php

namespace App\Http\Controllers\Admin;

use App\Models\MarketplaceOrder;
use App\Models\Order;
use App\Models\SyncLog;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use Yajra\DataTables\Facades\DataTables;
use App\Helpers\DataTableHelper;

use App\Jobs\ProcessRelogradeOrdersSync;
use Illuminate\Http\JsonResponse;
use Illuminate\View\View;

class OrdersController extends Controller
{
    public function index(): View
    {
        $isRunning = SyncLog::where('provider', 'relograde')
                            ->where('type', 'import')
                            ->where('entity', 'order_sync')
                            ->where('status', 'running')
                            ->exists();

        return view('admin.orders.index', compact('isRunning'));
    }

   public function data(Request $request): JsonResponse
    {
        $query = Order::query()->with('items')->latest();

        if ($request->filled('order_status')) {
            $query->where('order_status', $request->order_status);
        }

        DataTableHelper::applyDateFilter($query, $request);

        return DataTables::of($query)
            ->editColumn('created_at', function ($row) {
                return DataTableHelper::formatDateTime($row->created_at);
            })
            // Which supplier this purchase belongs to. The client's own point:
            // this screen gave no label at all. Static today because this
            // screen is Relograde's own order history only -- not a guess,
            // the Order model this reads from has no other source.
            ->addColumn('supplier', function ($row) {
                return '<span class="badge bg-light-primary text-primary px-2 py-1 rounded">Relograde</span>';
            })
            // What was actually bought -- the client's own point: this screen
            // showed a trx id and nothing about the product behind it, so
            // confirming the right thing was purchased meant opening the
            // Relograde dashboard separately.
            ->addColumn('product', function ($row) {
                $names = $row->items->pluck('product_name')->filter()->unique();

                if ($names->isEmpty()) {
                    return '<span class="text-muted" style="font-size:0.78rem;">—</span>';
                }

                return '<div class="text-dark" style="font-size:0.82rem;max-width:220px;">'
                    .e($names->implode(', ')).'</div>';
            })
            // The G2G/G2A order this purchase actually fulfilled, when it is
            // traceable -- the reverse of the link now shown on the
            // Marketplace Orders screen. fulfillment_reference is the one
            // thing OrderFulfilment stores that can be matched back to this
            // row's own trx.
            ->addColumn('fulfils_order', function ($row) {
                $order = MarketplaceOrder::where('fulfillment_reference', $row->trx)->first();

                if (! $order) {
                    return '<span class="text-muted" style="font-size:0.78rem;">—</span>';
                }

                return '<a href="'.route('admin.g2g.orders.view', $order->id).'" '
                    .'style="font-size:0.78rem;" target="_blank">'
                    .'<i class="bi bi-box-arrow-up-right"></i> '.e($order->order_id).'</a>';
            })
            ->addColumn('order_status_badge', function ($row) {
                $badgeConfig = DataTableHelper::relogradeStatusConfig($row->order_status);
                
                return '<span class="custom-badge" style="background-color: ' . $badgeConfig['badge_bg'] . '; color: ' . $badgeConfig['text_color'] . '; border: 1px solid ' . $badgeConfig['status_color'] . '; padding: 4px 12px; border-radius: 9px; font-weight: 600; display: inline-flex; align-items: center;">' 
                       . $badgeConfig['icon'] . $badgeConfig['display_name'] . 
                       '</span>';
            })
            ->editColumn('price_amount', function ($row) {
                $symbol = DataTableHelper::formatCurrency($row->price_currency);
                return '<strong>' . $symbol . number_format($row->price_amount, 2) . '</strong>';
            })
            ->editColumn('type', function ($row) {
                return strtoupper($row->type);
            })
            ->editColumn('price_currency', function ($row) {
                return strtoupper($row->price_currency);
            })
            ->addColumn('action', function ($row) {
                return '
                <div class="action-buttons">
                    <a href="' . route('admin.orders.view', $row->id) . '" class="action-btn view-btn" title="View Stack">
                        <i class="bi bi-eye-fill"></i>
                    </a>
                </div>';
            })
            ->rawColumns(['order_status_badge', 'price_amount', 'action', 'created_at', 'type', 'supplier', 'product', 'fulfils_order'])
            ->make(true);
    }

    public function view(Order $order): View
    {
        return view('admin.orders.view', compact('order'));
    }

    public function importorders(): JsonResponse
    {
        try {
            $alreadyRunning = SyncLog::where('provider', 'relograde')
                                    ->where('type', 'import')
                                    ->where('entity', 'order_sync')
                                    ->where('status', 'running')
                                    ->exists();

            if ($alreadyRunning) {
                return response()->json(['status' => false, 'message' => 'Synchronization is already active in background.']);
            }

            ProcessRelogradeOrdersSync::dispatch();

            return response()->json(['status' => true, 'message' => 'Relograde orders sync job has been dispatched successfully.']);
        } catch (\Exception $e) {
            return response()->json(['status' => false, 'message' => $e->getMessage()], 500);
        }
    }

    public function importStatus(): JsonResponse
    {
        $log = SyncLog::where('provider', 'relograde')
                      ->where('type', 'import')
                      ->where('entity', 'order_sync')
                      ->orderBy('id', 'desc')
                      ->first();

        return response()->json([
            'status' => $log ? $log->status : 'none',
            'message' => $log ? $log->message : ''
        ]);
    }

    public function stopImport(): JsonResponse
    {
        $runningLog = SyncLog::where('provider', 'relograde')
                             ->where('type', 'import')
                             ->where('entity', 'order_sync')
                             ->where('status', 'running')
                             ->first();

        if ($runningLog) {
            $runningLog->update([
                'status' => 'stopped',
                'stop_requested' => true,
                'completed_at' => now(),
                'message' => 'Sync forcefully stopped by administrator.'
            ]);
            return response()->json(['status' => true, 'message' => 'Sync process stop signal sent.']);
        }

        return response()->json(['status' => false, 'message' => 'No active synchronization process found.']);
    }

    public function destroy(Order $order): JsonResponse
    {
        try {
            $order->delete();
            return response()->json(['status' => true, 'message' => 'Order payload deleted successfully.']);
        } catch (\Exception $e) {
            return response()->json(['status' => false, 'message' => $e->getMessage()], 500);
        }
    }
}