<?php

namespace App\Http\Controllers\Admin;

use App\Helpers\DataTableHelper;
use App\Helpers\Helper;
use App\Helpers\OrderDisplayLabel;
use App\Http\Controllers\Controller;
use App\Jobs\ProcessG2GOrdersSync;
use App\Models\MarketplaceOrder;
use App\Models\G2GProductMapping;
use App\Models\SyncLog;
use App\Services\Fulfilment\FulfilmentRecovery;
use App\Services\Fulfilment\ManualFulfilment;
use App\Services\OverdueService;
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
                // The client's own ask: a red "New" tag, lasting 24 hours, to
                // tell which orders in this list still need a look -- rather
                // than scanning every row's timestamp by eye.
                $badge = $row->created_at && $row->created_at->gt(now()->subDay())
                    ? '<span class="badge bg-danger text-white px-2 py-1 rounded me-1" style="font-size:0.65rem;font-weight:700;letter-spacing:0.3px;">NEW</span>'
                    : '';

                return $badge.DataTableHelper::formatDateTime($row->created_at);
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
            // Which product this order was actually for -- the client's own
            // point: neither this screen nor Supplier Purchases said, so
            // confirming the right thing was bought meant opening the order
            // individually and cross-referencing by hand.
            ->addColumn('product', function ($row) {
                $product = $this->resolveOrderProduct($row);

                if ($product === null) {
                    return '<span class="text-muted" style="font-size:0.78rem;">—</span>';
                }

                return '<div class="text-dark" style="font-size:0.82rem;max-width:220px;">'.e($product->name).'</div>';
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

                $productMapping = $this->resolveOrderMapping($row);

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

                // g2g_product_mappings.supplier_cost has no currency column of its
                // own -- it's written in PricingEngine's configured retail currency
                // (SyncProductToG2GJob's own $finalG2GPrice), not the order's own
                // currency. Shown with no unit at all, right under a properly
                // labelled order total, it read as if it were the same currency as
                // that line -- which is exactly the kind of thing that looks like
                // "the display currency is wrong" without actually being a wrong
                // number, just an unlabelled one.
                $costCurrency = strtoupper((string) config('services.pricing.retail_currency', 'EUR'));

                return '<div class="lh-sm">
                        <span class="fw-bold text-dark font-monospace d-block" style="font-size:0.9rem;">
                            '.$currencyLabel.' '.number_format($totalRetail, 2).'
                        </span>

                        <small class="text-muted text-xs font-monospace d-block">
                            Cost: '.e($costCurrency).' '.number_format($totalCost, 2).'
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
                // Use OrderDisplayLabel for the main status label
                $labelInfo = OrderDisplayLabel::label(
                    $row->fulfillment_status,
                    $row->payment_confirmed_at ? \Carbon\Carbon::parse($row->payment_confirmed_at) : null,
                    $row->order_status,
                    $row->marketplace ?? 'g2g'
                );

                $class = match ($labelInfo['type']) {
                    'purchased' => 'badge-available',
                    'in_progress' => 'badge-pending',
                    'held' => 'badge-unavailable',
                    'warning' => 'badge-unavailable',
                    'reconciling' => 'badge-unavailable',
                    'inconsistent' => 'badge-unavailable',
                    'awaiting_payment' => 'badge-pending',
                    'cancelled' => 'badge-unavailable',
                    'imported' => 'badge-pending',
                    default => 'badge-pending',
                };

                $html = '<div class="lh-sm"><span class="custom-badge '.$class.'">'.e($labelInfo['label']).'</span>';

                if ($row->fulfillment_supplier) {
                    $html .= '<small class="text-muted d-block mt-1">'.e(ucfirst($row->fulfillment_supplier)).'</small>';

                    // Relograde's own purchase record for this order, when there
                    // is one -- the client's own ask: confirming the right thing
                    // was bought from the right purchase used to mean searching
                    // Supplier Purchases by hand.
                    if ($row->fulfillment_supplier === 'relograde' && $row->fulfillment_reference) {
                        $purchase = \App\Models\Order::where('trx', $row->fulfillment_reference)->first();

                        if ($purchase) {
                            $html .= '<a href="'.route('admin.orders.view', $purchase->id).'" '
                                .'class="d-block mt-1" style="font-size:0.7rem;" target="_blank">'
                                .'<i class="bi bi-box-arrow-up-right"></i> View supplier purchase</a>';
                        }
                    }
                }

                if ($row->fulfillment_error) {
                    $html .= '<small class="text-danger d-block mt-1" style="font-size:0.7rem;">'
                        .e(\Illuminate\Support\Str::limit($row->fulfillment_error, 90)).'</small>';
                }

                // Overdue badge
                $overdueService = new \App\Services\OverdueService();
                if ($overdueService->isOverduePublic($row)) {
                    $startTime = $row->fulfillment_held_at ? \Carbon\Carbon::parse($row->fulfillment_held_at) : ($row->api_created_at ? \Carbon\Carbon::parse($row->api_created_at) : null);
                    $overdueLabel = $startTime ? 'Overdue - waiting ' . $startTime->diffForHumans() . ' ago' : 'Overdue (start time unknown)';
                    $html .= '<div class="mt-1"><span class="badge bg-danger">' . e($overdueLabel) . '</span></div>';
                }

                // Hold code, held-since time and next step for held/unknown orders
                if (in_array($row->fulfillment_status, ['held', 'unknown'], true) && $row->fulfillment_hold_code) {
                    $holdConfig = \App\Helpers\DataTableHelper::fulfillmentHoldConfig($row->fulfillment_hold_code, $row->fulfillment_status);
                    $holdColor = match ($holdConfig['color']) {
                        'red'   => '#dc2626',
                        'amber' => '#d97706',
                        'gray'  => '#64748b',
                        default => '#64748b',
                    };

                    $html .= '<div class="mt-2" style="font-size:0.72rem;">'
                        .'<span class="badge" style="background-color: '.$holdColor.'15; color: '.$holdColor.'; border: 1px solid '.$holdColor.'40; font-weight:600;">'
                        .e($holdConfig['label']).'</span>';

                    if ($row->fulfillment_held_at) {
                        $html .= '<div class="text-muted mt-1">Held since: '.e(DataTableHelper::formatDateTime($row->fulfillment_held_at)).'</div>';
                    }

                    $html .= '<div class="mt-1" style="color:#475569;">'.e($holdConfig['next_step']).'</div>'
                        .'</div>';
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
            ->rawColumns(['order_status', 'marketplace', 'product', 'quantities', 'financials', 'fulfillment', 'action', 'created_at'])
            ->make(true);
    }

    /**
     * The local product this order was for, resolved the same way each
     * marketplace's own fulfilment path resolves it -- G2G by its product
     * mapping, G2A by its listing's external_product_id (see
     * PurchasePreflight's own resolvers, which this mirrors for display
     * rather than for a purchase decision).
     */
    private function resolveOrderProduct(MarketplaceOrder $row): ?\App\Models\Product
    {
        if (empty($row->product_id)) {
            return null;
        }

        if ($row->marketplace === MarketplaceOrder::MARKETPLACE_G2A) {
            return \App\Models\MarketplaceListing::forMarketplace(MarketplaceOrder::MARKETPLACE_G2A)
                ->where('external_product_id', $row->product_id)
                ->first()?->product;
        }

        return $this->resolveOrderMapping($row)?->product;
    }

    /**
     * The G2G mapping for an order. The offer id names the exact listing that was
     * bought; the G2G product id covers every denomination of a brand, so it is only
     * trusted when it points at a single mapping. Otherwise nothing is shown rather
     * than a guess that could name the wrong product.
     */
    private function resolveOrderMapping(MarketplaceOrder $row): ?G2GProductMapping
    {
        if (! empty($row->offer_id)) {
            $byOffer = G2GProductMapping::where('g2g_offer_id', $row->offer_id)->first();

            if ($byOffer) {
                return $byOffer;
            }
        }

        if (empty($row->product_id)) {
            return null;
        }

        $byProduct = G2GProductMapping::where('g2g_product_id', $row->product_id)->limit(2)->get();

        return $byProduct->count() === 1 ? $byProduct->first() : null;
    }

    public function view($id)
    {
        $order = MarketplaceOrder::findOrFail($id);

        $labelInfo = OrderDisplayLabel::label(
            $order->fulfillment_status,
            $order->payment_confirmed_at ? \Carbon\Carbon::parse($order->payment_confirmed_at) : null,
            $order->order_status,
            $order->marketplace ?? 'g2g'
        );

        $holdConfig = null;
        if (in_array($order->fulfillment_status, ['held', 'unknown'], true) && $order->fulfillment_hold_code) {
            $holdConfig = \App\Helpers\DataTableHelper::fulfillmentHoldConfig($order->fulfillment_hold_code, $order->fulfillment_status);
        }

        // Manual delivery card: for a G2G/G2A order not yet delivered, or a G2G
        // order already delivered but where G2G has since opened a case and sent
        // a new, case-linked delivery request -- a replacement (the client's own
        // ask: "a way to manually push a replacement code ... providing if the
        // case was opened"). Shows which product and supplier this order was
        // meant to be bought from, so the operator knows where to buy the code.
        $manual         = null;
        $isG2A          = $order->marketplace === MarketplaceOrder::MARKETPLACE_G2A;
        $replacementId  = $isG2A ? null : app(ManualFulfilment::class)->replacementDeliveryIdFor($order);
        $notYetDelivered = $order->fulfillment_status !== 'purchased' && $order->g2g_delivery_status !== 'submitted';

        if (in_array($order->marketplace, [MarketplaceOrder::MARKETPLACE_G2G, MarketplaceOrder::MARKETPLACE_G2A], true)
            && ($notYetDelivered || $replacementId !== null)) {
            $product = $this->resolveOrderProduct($order);
            $offer   = $product?->bestOffer();

            $manual = [
                'product_name'  => $product?->name,
                'supplier'      => $offer?->supplier_key,
                'supplier_sku'  => $offer?->supplier_sku,
                'cost'          => $offer ? number_format((float) $offer->cost_price, 2).' '.strtoupper((string) $offer->currency) : null,
                // G2A pulls keys from us and has no delivery id to wait for.
                'has_delivery_id' => $isG2A || $replacementId !== null || app(ManualFulfilment::class)->deliveryIdFor($order) !== null,
                'marketplace'     => $isG2A ? 'G2A' : 'G2G',
                'is_replacement'  => $replacementId !== null,
            ];
        }

        $productMapping = $isG2A ? null : $this->resolveOrderMapping($order);
        $timeline       = $this->orderTimeline($order);

        return view('admin.g2g-orders.view', compact('order', 'holdConfig', 'labelInfo', 'manual', 'productMapping', 'timeline'));
    }

    /**
     * What happened to an order, in plain words, oldest first.
     *
     * Read-only: built from the marketplace messages and the purchase/delivery log
     * entries that are already stored for the order. Nothing here is a new record.
     *
     * @return array<int, array{at: \Carbon\Carbon, title: string, detail: ?string, tone: string}>
     */
    private function orderTimeline(MarketplaceOrder $order): array
    {
        $titles = [
            'order.created'         => 'Order placed',
            'order.confirmed'       => 'Payment confirmed',
            'order.api_delivery'    => 'The marketplace asked for the code',
            'order.delivery_status' => 'Delivery status updated',
            'order.completed'       => 'Order completed',
            'order.case_opened'     => 'Buyer opened a case',
            'order.cancelled'       => 'Order cancelled',
            'order.refunded'        => 'Order refunded',
        ];

        $steps = [];

        $events = \App\Models\WebhookEvent::where('marketplace', $order->marketplace)
            ->where('order_id', $order->order_id)
            ->orderBy('id')
            ->get();

        foreach ($events as $event) {
            $failed = $event->status === \App\Models\WebhookEvent::STATUS_FAILED;

            $steps[] = [
                'at'     => $event->created_at,
                'title'  => $titles[$event->event_type] ?? $event->event_type,
                'detail' => $failed ? 'We could not process this message: '.\Illuminate\Support\Str::limit((string) $event->error, 120) : null,
                'tone'   => $failed ? 'bad' : (in_array($event->event_type, ['order.cancelled', 'order.refunded', 'order.case_opened'], true) ? 'bad' : 'neutral'),
            ];
        }

        $logs = SyncLog::where('entity_id', $order->order_id)
            ->whereIn('type', ['order_purchase', 'order_delivery'])
            ->orderBy('id')
            ->get();

        foreach ($logs as $log) {
            $ok = $log->status === 'success';

            $steps[] = [
                'at'     => $log->created_at,
                'title'  => ($log->type === 'order_purchase' ? 'Supplier purchase' : 'Code sent to the marketplace').($ok ? ': succeeded' : ': did not go through'),
                'detail' => \Illuminate\Support\Str::limit((string) $log->message, 160) ?: null,
                'tone'   => $ok ? 'ok' : 'bad',
            ];
        }

        usort($steps, fn ($a, $b) => $a['at'] <=> $b['at']);

        return $steps;
    }

    /** Ask G2G whether a code can still be delivered for this order. */
    public function manualCheck(ManualFulfilment $manual, $id): JsonResponse
    {
        $gate = $manual->check(MarketplaceOrder::findOrFail($id));

        return response()->json([
            'status'  => $gate['ok'] ? 'success' : 'locked',
            'message' => $gate['ok'] ? 'G2G confirms this order is waiting for delivery.' : $gate['reason'],
        ]);
    }

    /** Deliver a code the operator bought by hand. */
    public function manualPush(Request $request, ManualFulfilment $manual, $id): JsonResponse
    {
        $order = MarketplaceOrder::findOrFail($id);

        $validated = $request->validate(['codes' => 'required|string|max:5000']);

        $result = $manual->push(
            $order,
            preg_split('/\r\n|\r|\n/', $validated['codes']),
            (string) ($request->user()?->email ?? 'unknown')
        );

        return response()->json(
            ['status' => $result['ok'] ? 'success' : 'error', 'message' => $result['message']],
            $result['ok'] ? 200 : 422
        );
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

            // Recording the code is not delivering it. For G2G the code still has to
            // be sent, otherwise the order sits in "Delivering" with the buyer
            // waiting. Said plainly in the reply either way.
            $order->refresh();

            if ($order->marketplace !== MarketplaceOrder::MARKETPLACE_G2G) {
                return response()->json(['status' => 'success', 'message' => 'Recorded as purchased and closed.']);
            }

            if (empty($order->g2g_delivery_id)) {
                return response()->json([
                    'status'  => 'success',
                    'message' => 'Recorded, but NOT sent to G2G: G2G has not asked for delivery of this order '
                        .'(no delivery id). Use "Push code" on the order page once it can be delivered.',
                ]);
            }

            $outcome = app(\App\Services\Fulfilment\G2GDeliverySubmitter::class)->submit($order, $order->g2g_delivery_id);

            return response()->json([
                'status'  => $outcome->successful() ? 'success' : 'error',
                'message' => $outcome->successful()
                    ? 'Recorded, and the code was sent to G2G.'
                    : 'Recorded, but NOT sent to G2G: '.$outcome->message,
            ], $outcome->successful() ? 200 : 422);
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
