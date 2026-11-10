@extends('layouts.admin')
@section('title', 'View G2G Order Detail')

@section('content')
    <div class="main-card">
        @include('admin.partials.page-header', [
            'icon' => 'bi bi-receipt-cutoff',
            'title' => 'View G2G Order Detail',
            'subtitle' => 'Detailed information registry and core metrics for G2G transaction logs',
            'show_back' => true,
            'back_url' => route('admin.g2g.orders.index'),
        ])
    </div>

    @php
        $statusConfig = \App\Helpers\Helper::g2gStatusConfig($order->order_status);

        // Resolved by the controller by offer id first. A G2G product id covers many
        // of our products, so looking up by it alone picked the wrong cost.
        $productMapping = $productMapping ?? null;
        $supplierCostUnit = $productMapping ? (float) $productMapping->supplier_cost : 0.0;
        $markupPercent = $productMapping ? $productMapping->markup_percentage_stored : '0';

        $purchasedQty = (int) ($order->purchased_qty ?? 1);
        $totalSupplierCost = $supplierCostUnit * $purchasedQty;

        $costFromMapping = $supplierCostUnit > 0;

        if ($supplierCostUnit == 0.0 && $markupPercent != '0' && $markupPercent != 'Custom') {
            $supplierCostUnit = (float) $order->unit_price / (1 + (float) $markupPercent / 100);
            $totalSupplierCost = $supplierCostUnit * $purchasedQty;
        }

        // The mapping's cost is in our pricing currency, but the sale (amount, fee) is in
        // the buyer's currency. Subtracting one from the other as if they matched is how
        // an order showed a cost of 28.75 against a 17.69 GBP sale and a loss that did not
        // exist. Convert when a rate is known; otherwise say the two cannot be compared.
        $costCurrency = strtoupper((string) config('services.pricing.retail_currency', 'EUR'));
        $saleCurrency = strtoupper((string) ($order->currency ?? ''));
        $costInSaleCurrency = $totalSupplierCost;
        $ledgerComparable = true;

        if ($costFromMapping && $saleCurrency !== '' && $saleCurrency !== $costCurrency) {
            $converted = app(\App\Services\Fulfilment\PurchasePreflight::class)->convert($totalSupplierCost, $costCurrency, $saleCurrency);
            $converted === null ? $ledgerComparable = false : $costInSaleCurrency = $converted;
        }

        $netProfit = $ledgerComparable
            ? (float) $order->amount - $costInSaleCurrency - (float) ($order->commission_fee ?? 0)
            : null;
        $profitMarginRate = ($netProfit !== null && $order->amount > 0) ? ($netProfit / $order->amount) * 100 : 0;
    @endphp

    <div class="ledger-terminal mt-4">
        <div class="lt-hero">
            <div class="lt-hero-glow"></div>
            <div class="lt-hero-top">
                <div class="lt-hero-id">
                    <span class="lt-eyebrow">Order Identifier</span>
                    <div class="d-flex align-items-center gap-2 mt-1 flex-wrap">
                        <span class="lt-hero-number">#{{ $order->order_id }}</span>
                        <span class="lt-status-pill"
                            style="--pill-bg: {{ $statusConfig['badge_bg'] }}; --pill-fg: {{ $statusConfig['status_color'] }};">
                            <i class="bi bi-record-fill"></i>{{ $statusConfig['display_name'] }}
                        </span>
                        @if ($labelInfo)
                        <span class="badge ms-2"
                            style="font-size: 0.7rem; font-weight: 600;
                                background-color: {{ $labelInfo['type'] === 'warning' ? '#fef3c7' : ($labelInfo['type'] === 'cancelled' ? '#fecaca' : ($labelInfo['type'] === 'awaiting_payment' ? '#dbeafe' : '#f1f5f9')) }};
                                color: {{ $labelInfo['type'] === 'warning' ? '#b45309' : ($labelInfo['type'] === 'cancelled' ? '#991b1b' : ($labelInfo['type'] === 'awaiting_payment' ? '#1e40af' : '#64748b')) }};
                                border: 1px solid {{ $labelInfo['type'] === 'warning' ? '#fde68a' : ($labelInfo['type'] === 'cancelled' ? '#fca5a5' : ($labelInfo['type'] === 'awaiting_payment' ? '#bfdbfe' : '#cbd5e1')) }};">
                            {{ $labelInfo['label'] }}
                        </span>
                        @endif
                    </div>
                </div>
                <div class="lt-hero-amount text-md-end">
                    <span class="lt-eyebrow">Gross Account Value</span>
                    <div class="lt-hero-figure mt-1">
                        {{ number_format($order->amount, 2) }}<span class="lt-hero-currency">{{ $order->currency }}</span>
                    </div>
                    <span class="lt-hero-sub">Indexed rate {{ number_format($order->unit_price, 2) }} / unit</span>
                </div>
            </div>

            <div class="lt-hero-strip">
                <div class="lt-strip-item">
                    <i class="bi bi-box-seam"></i>
                    <div>
                        <span class="lt-strip-lbl">Inbound Qty</span>
                        <span class="lt-strip-val">{{ number_format($order->purchased_qty) }} units</span>
                    </div>
                </div>
                <div class="lt-strip-divider"></div>
                <div class="lt-strip-item">
                    <i class="bi bi-truck"></i>
                    <div>
                        <span class="lt-strip-lbl">Dispatched</span>
                        <span class="lt-strip-val text-emerald">{{ number_format($order->delivered_qty) }} sent</span>
                    </div>
                </div>
                <div class="lt-strip-divider"></div>
                <div class="lt-strip-item">
                    <i class="bi bi-graph-up-arrow"></i>
                    <div>
                        <span class="lt-strip-lbl">Markup Rate</span>
                        <span class="lt-strip-val text-violet">+{{ $markupPercent }}%</span>
                    </div>
                </div>
                <div class="lt-strip-divider"></div>
                <div class="lt-strip-item">
                    <i class="bi bi-credit-card-2-back"></i>
                    <div>
                        <span class="lt-strip-lbl">Payment</span>
                        <span
                            class="lt-strip-val">{{ str_replace('_', ' ', $order->order_payment_status ?? 'N/A') }}</span>
                    </div>
                </div>
            </div>
        </div>

        {{-- WHAT TO DO: the answer first, the detail below --}}
        @php
            $summaryTone = match ($labelInfo['type'] ?? '') {
                'purchased', 'imported' => '#16a34a',
                'cancelled' => '#94a3b8',
                'held', 'reconciling', 'inconsistent' => '#dc2626',
                default => '#d97706',
            };
        @endphp
        <div class="row g-4 mt-1">
            <div class="col-12">
                <div class="lt-card" style="border-left: 4px solid {{ $summaryTone }};">
                    <div class="lt-card-body">
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
                            <div>
                                <span class="lt-eyebrow">What to do</span>
                                <div style="font-size:1.05rem; font-weight:700; color:#0f172a;">
                                    {{ $labelInfo['label'] ?? 'Nothing to do' }}
                                </div>
                                @if ($holdConfig)
                                    <div class="text-muted" style="font-size:0.85rem;">{{ $holdConfig['next_step'] }}</div>
                                @endif
                                @if ($manual)
                                    @if ($manual['is_replacement'] ?? false)
                                        <div class="mt-2" style="font-size:0.85rem; color:#dc2626;">
                                            G2G opened a case on this order and is asking for a replacement code.
                                        </div>
                                    @endif
                                    <div class="mt-2" style="font-size:0.85rem; color:#475569;">
                                        Product: <b>{{ $manual['product_name'] ?? 'not matched - check the order on '.$manual['marketplace'] }}</b>
                                        &middot; Supplier: <b>{{ $manual['supplier'] ? ucfirst($manual['supplier']) : 'none in stock' }}</b>
                                        &middot; Expected cost: <b>{{ $manual['cost'] ?? '-' }}</b>
                                    </div>
                                @endif
                            </div>
                            @if ($manual)
                                <a href="#manual-delivery" class="btn btn-primary">
                                    {{ ($manual['is_replacement'] ?? false) ? 'Push replacement code to' : 'Push a code to' }} {{ $manual['marketplace'] }} &darr;
                                </a>
                            @endif
                        </div>
                    </div>
                </div>
            </div>

            {{-- FULFILLMENT DETAILS --}}
            @if ($holdConfig || $labelInfo)
            <div class="col-12">
                <div class="lt-card mb-4">
                    <div class="lt-card-head">
                        <span class="lt-card-title"><i class="bi bi-shield-exclamation"></i>Fulfillment Details</span>
                    </div>
                    <div class="lt-card-body">
                        @if ($labelInfo)
                        <div class="mb-3">
                            <span class="lt-eyebrow">Fulfillment Status</span>
                            <span class="badge ms-2"
                                style="font-size: 0.7rem; font-weight: 600;
                                    background-color: {{ $labelInfo['type'] === 'warning' ? '#fef3c7' : ($labelInfo['type'] === 'cancelled' ? '#fecaca' : ($labelInfo['type'] === 'awaiting_payment' ? '#dbeafe' : '#f1f5f9')) }};
                                    color: {{ $labelInfo['type'] === 'warning' ? '#b45309' : ($labelInfo['type'] === 'cancelled' ? '#991b1b' : ($labelInfo['type'] === 'awaiting_payment' ? '#1e40af' : '#64748b')) }};
                                    border: 1px solid {{ $labelInfo['type'] === 'warning' ? '#fde68a' : ($labelInfo['type'] === 'cancelled' ? '#fca5a5' : ($labelInfo['type'] === 'awaiting_payment' ? '#bfdbfe' : '#cbd5e1')) }};">
                                {{ $labelInfo['label'] }}
                            </span>
                        </div>
                        @endif
                        @if ($holdConfig)
                        <div class="row g-3">
                            <div class="col-md-6">
                                <div class="lt-mini-field">
                                    <span class="lt-eyebrow">Hold Reason</span>
                                    <span class="lt-mini-val">
                                        <span class="badge" style="background-color: {{ $holdConfig['color'] === 'red' ? '#fef2f2' : ($holdConfig['color'] === 'amber' ? '#fffbeb' : '#f1f5f9') }}; color: {{ $holdConfig['color'] === 'red' ? '#dc2626' : ($holdConfig['color'] === 'amber' ? '#d97706' : '#64748b') }}; border: 1px solid {{ $holdConfig['color'] === 'red' ? '#fecaca' : ($holdConfig['color'] === 'amber' ? '#fde68a' : '#cbd5e1') }}; font-weight:600;">
                                            {{ $holdConfig['label'] }}
                                        </span>
                                    </span>
                                </div>
                            </div>
                            <div class="col-md-6">
                                @if ($order->fulfillment_held_at)
                                <div class="lt-mini-field">
                                    <span class="lt-eyebrow">Held Since</span>
                                    <span class="lt-mini-val">{{ \App\Helpers\DataTableHelper::formatDateTime($order->fulfillment_held_at) }}</span>
                                </div>
                                @endif
                            </div>
                        </div>
                        <div class="mt-3">
                            <span class="lt-eyebrow">Next Step</span>
                            <div class="lt-mini-val" style="color:#475569; font-size:0.85rem;">{{ $holdConfig['next_step'] }}</div>
                        </div>
                        @if (!empty($order->fulfillment_error))
                        <div class="mt-3">
                            <span class="lt-eyebrow">Full Error</span>
                            <pre class="lt-mini-val" style="white-space: pre-wrap; word-break: break-word; background:#f8fafc; padding:0.75rem; border-radius:4px; font-size:0.75rem; line-height:1.5; margin:0;">{{ $order->fulfillment_error }}</pre>
                        </div>
                        @endif
                        @endif
                    </div>
                </div>
            </div>
            @endif

            {{-- MANUAL DELIVERY --}}
            @if ($manual)
            <div class="col-12" id="manual-delivery">
                <div class="lt-card mb-4">
                    <div class="lt-card-head">
                        <span class="lt-card-title"><i class="bi bi-key"></i>Manual Delivery</span>
                    </div>
                    <div class="lt-card-body">
                        @if ($manual['is_replacement'] ?? false)
                            <div class="alert alert-danger py-2 mb-3" style="font-size:0.82rem;">
                                This order was already delivered, but G2G opened a case and sent a new delivery request for
                                it &mdash; most likely the original code was wrong. Paste the correct code below; only this new
                                code is sent, the original one is not resent.
                            </div>
                        @endif
                        <p style="font-size:0.85rem; color:#475569;">
                            <b>Push {{ ($manual['is_replacement'] ?? false) ? 'a replacement code' : 'a code' }}:</b> use this when you have the code (for example you bought it yourself from the
                            supplier below). Paste it here and push it to {{ $manual['marketplace'] }}.
                            @if ($manual['marketplace'] === 'G2A')
                                G2A collects keys from us itself, so the code is saved against this order and G2A receives it the
                                next time it checks. Nothing is saved if G2A released the order or its reservation expired.
                            @elseif ($manual['is_replacement'] ?? false)
                                G2G is asked for the order's live status first; if the buyer cancelled it, nothing is sent.
                            @else
                                G2G is asked for the order's live status first; if it was cancelled or timed out, nothing is sent.
                            @endif
                        </p>
                        <p style="font-size:0.8rem; color:#64748b;">
                            <b>Supplier charged you but there is no code?</b> That is a different case: use the Reconcile button
                            (warning triangle) on the Orders list. It records what the supplier charged and, for G2G, sends the code.
                        </p>

                        <div class="row g-3 mb-3">
                            <div class="col-md-4">
                                <span class="lt-eyebrow">Product</span>
                                <div class="lt-mini-val">{{ $manual['product_name'] ?? 'Not matched - check the order on G2G' }}</div>
                            </div>
                            <div class="col-md-4">
                                <span class="lt-eyebrow">Intended Supplier</span>
                                <div class="lt-mini-val">{{ $manual['supplier'] ? ucfirst($manual['supplier']) : 'None in stock' }}
                                    @if ($manual['supplier_sku'])<small class="text-muted d-block">SKU: {{ $manual['supplier_sku'] }}</small>@endif
                                </div>
                            </div>
                            <div class="col-md-4">
                                <span class="lt-eyebrow">Expected Cost</span>
                                <div class="lt-mini-val">{{ $manual['cost'] ?? '-' }}</div>
                            </div>
                        </div>

                        @unless ($manual['has_delivery_id'])
                            <div class="alert alert-warning py-2" style="font-size:0.82rem;">
                                G2G has not asked for delivery of this order yet, so a code cannot be pushed. Try again once the order shows "To Deliver".
                            </div>
                        @endunless

                        <label class="lt-eyebrow" for="manual-codes">Code(s) - one per line, {{ max(1, (int) $order->purchased_qty) }} needed</label>
                        <textarea id="manual-codes" class="form-control font-monospace mb-2" rows="{{ min(6, max(2, (int) $order->purchased_qty)) }}" autocomplete="off"></textarea>

                        <div id="manual-msg" class="mb-2" style="font-size:0.85rem;"></div>

                        <button type="button" id="manual-check-btn" class="btn btn-outline-secondary btn-sm">Check if {{ $manual['marketplace'] }} still wants it</button>
                        <button type="button" id="manual-push-btn" class="btn btn-primary btn-sm">{{ ($manual['is_replacement'] ?? false) ? 'Push replacement code to' : 'Push code to' }} {{ $manual['marketplace'] }}</button>
                    </div>
                </div>
            </div>
            @endif
        </div>

        <div class="row g-4 mt-1">
            {{-- MAIN STACK (LEFT) --}}
            <div class="col-lg-8">

                {{-- FINANCIAL SETTLEMENT LEDGER --}}
                <div class="lt-card mb-4">
                    <div class="lt-card-head">
                        <span class="lt-card-title"><i class="bi bi-wallet2"></i>Financial Settlement Ledger</span>
                        <span class="lt-card-meta">Settled in {{ strtoupper($order->currency ?? 'USD') }}</span>
                    </div>
                    <div class="lt-card-body">
                        <div class="lt-ledger-row">
                            <span class="lt-ledger-lbl">Inbound Supplier Cost
                                @if ($costFromMapping && $saleCurrency !== '' && $saleCurrency !== $costCurrency)
                                    <em>(listed in {{ $costCurrency }})</em>
                                @endif
                            </span>
                            <span class="lt-ledger-val">
                                {{ number_format($totalSupplierCost, 2) }} {{ $costFromMapping ? $costCurrency : $saleCurrency }}
                                @if ($ledgerComparable && $costInSaleCurrency !== $totalSupplierCost)
                                    <small class="text-muted d-block">&asymp; {{ number_format($costInSaleCurrency, 2) }} {{ $saleCurrency }}</small>
                                @endif
                            </span>
                        </div>
                        <div class="lt-ledger-row">
                            <span class="lt-ledger-lbl">G2G Gateway Fee
                                <em>({{ $order->commission_fee_rate ?? 0 }}%)</em></span>
                            <span
                                class="lt-ledger-val text-rose">&minus;{{ number_format($order->commission_fee ?? 0, 2) }} {{ $saleCurrency }}</span>
                        </div>
                        <div class="lt-ledger-row lt-ledger-total">
                            <span class="lt-ledger-lbl">Net Operating Yield</span>
                            @if ($netProfit === null)
                                <span class="lt-ledger-val text-muted" style="font-size:0.8rem;">
                                    Cannot be worked out: the cost is in {{ $costCurrency }} and the sale in {{ $saleCurrency }}, and there is no exchange rate.
                                </span>
                            @else
                                <span class="lt-ledger-val {{ $netProfit >= 0 ? 'text-emerald' : 'text-rose' }}">
                                    {{ $netProfit >= 0 ? '+' : '' }}{{ number_format($netProfit, 2) }} {{ $saleCurrency }}
                                </span>
                            @endif
                        </div>

                        @if ($netProfit !== null)
                        <div class="lt-retention mt-3">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <span class="lt-retention-lbl">Profit Retention Efficiency</span>
                                <span class="lt-retention-val {{ $netProfit >= 0 ? 'text-emerald' : 'text-rose' }}">
                                    {{ number_format($profitMarginRate, 1) }}%
                                </span>
                            </div>
                            <div class="lt-retention-track">
                                <div class="lt-retention-fill {{ $netProfit >= 0 ? 'is-positive' : 'is-negative' }}"
                                    style="width: {{ max(0, min(100, abs($profitMarginRate))) }}%;"></div>
                            </div>
                        </div>
                        @endif
                    </div>
                </div>

                {{-- CORE ASSET PIPELINE --}}
                <div class="lt-card mb-4">
                    <div class="lt-card-head">
                        <span class="lt-card-title"><i class="bi bi-diagram-3"></i>Marketplace Asset Infrastructure
                            Mapping</span>
                    </div>
                    <div class="lt-card-body">
                        <div class="lt-service-block">
                            <span class="lt-eyebrow">Active Service Classification</span>
                            <div class="lt-service-name mt-1">
                                <i class="bi bi-cpu-fill"></i>
                                {{ $order->offer_service_type ?? 'Digital Fulfillment Package Node' }}
                            </div>
                        </div>
                        <div class="row g-2 mt-1">
                            <div class="col-md-6">
                                <div class="lt-mini-field">
                                    <span class="lt-eyebrow">Product Node Identifier</span>
                                    <span class="lt-mini-val">{{ $order->product_id ?? 'N/A' }}</span>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="lt-mini-field">
                                    <span class="lt-eyebrow">Offer Sync Route Node</span>
                                    <span class="lt-mini-val">{{ $order->offer_id ?? 'N/A' }}</span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                {{-- FULFILLMENT ANOMALIES --}}
                <div class="lt-card">
                    <div class="lt-card-head">
                        <span class="lt-card-title"><i class="bi bi-shield-exclamation"></i>Fulfillment Anomalies Ingestion
                            Logs</span>
                    </div>
                    <div class="lt-card-body">
                        <div class="row g-3 text-center">
                            <div class="col-4">
                                <div class="lt-anomaly {{ $order->refunded_qty > 0 ? 'is-rose' : '' }}">
                                    <i class="bi bi-arrow-counterclockwise"></i>
                                    <span class="lt-anomaly-lbl">Total Refunded</span>
                                    <span class="lt-anomaly-val">{{ number_format($order->refunded_qty) }}</span>
                                </div>
                            </div>
                            <div class="col-4">
                                <div class="lt-anomaly {{ $order->defected_qty > 0 ? 'is-amber' : '' }}">
                                    <i class="bi bi-exclamation-triangle"></i>
                                    <span class="lt-anomaly-lbl">Defect Flags</span>
                                    <span class="lt-anomaly-val">{{ number_format($order->defected_qty) }}</span>
                                </div>
                            </div>
                            <div class="col-4">
                                <div class="lt-anomaly {{ $order->replacement_qty > 0 ? 'is-violet' : '' }}">
                                    <i class="bi bi-arrow-repeat"></i>
                                    <span class="lt-anomaly-lbl">Replacement Dispatches</span>
                                    <span class="lt-anomaly-val">{{ number_format($order->replacement_qty) }}</span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

            </div>

            {{-- SIDEBAR PANEL (RIGHT) --}}
            <div class="col-lg-4">

                {{-- DISTRIBUTED CLUSTER ENDPOINTS --}}
                <div class="lt-card mb-4">
                    <div class="lt-card-head">
                        <span class="lt-card-title"><i class="bi bi-hdd-network"></i>Distributed Cluster Endpoints</span>
                    </div>
                    <div class="lt-card-body">
                        <div class="lt-endpoint mb-2">
                            <span class="lt-eyebrow">Merchant Terminal Sync</span>
                            <div class="d-flex align-items-center mt-2">
                                <div class="lt-endpoint-icon"><i class="bi bi-shop"></i></div>
                                <div class="overflow-hidden">
                                    <strong
                                        class="lt-endpoint-name">{{ $order->seller_store_name ?? 'API Profile Terminal' }}</strong>
                                    <span class="lt-endpoint-uid">UID: {{ $order->seller_id }}</span>
                                </div>
                            </div>
                        </div>

                        <div class="lt-endpoint">
                            <span class="lt-eyebrow">Client Terminal Endpoint</span>
                            <div class="d-flex align-items-center mt-2">
                                <div class="lt-endpoint-icon lt-endpoint-icon--verified"><i
                                        class="bi bi-shield-check"></i></div>
                                <div class="overflow-hidden">
                                    <strong class="lt-endpoint-name">Verified User Node</strong>
                                    <span class="lt-endpoint-uid">UID: {{ $order->buyer_id }}</span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                {{-- WHAT HAPPENED TO THIS ORDER --}}
                <div class="lt-card mb-4">
                    <div class="lt-card-head">
                        <span class="lt-card-title"><i class="bi bi-list-check"></i>What happened to this order</span>
                    </div>
                    <div class="lt-card-body">
                        @forelse ($timeline as $step)
                            <div class="lt-timeline-item">
                                <span class="lt-timeline-dot {{ $step['tone'] === 'ok' ? 'lt-timeline-dot--active' : '' }}"></span>
                                <div class="lt-timeline-title {{ $step['tone'] === 'bad' ? 'text-rose' : ($step['tone'] === 'ok' ? 'text-emerald' : '') }}">{{ $step['title'] }}</div>
                                @if ($step['detail'])
                                    <div class="text-muted" style="font-size:0.75rem; word-break: break-word;">{{ $step['detail'] }}</div>
                                @endif
                                <div class="lt-timeline-time">{{ $step['at']->format('d M Y, h:i A') }}</div>
                            </div>
                        @empty
                            <div class="text-muted" style="font-size:0.85rem;">Nothing has been recorded for this order yet.</div>
                        @endforelse
                    </div>
                </div>

                {{-- INGESTION CHRONOLOGY LOG --}}
                <div class="lt-card">
                    <div class="lt-card-head">
                        <span class="lt-card-title"><i class="bi bi-clock-history"></i>Ingestion Chronology Log</span>
                    </div>
                    <div class="lt-card-body">
                        <div class="lt-timeline">
                            @if ($order->api_created_at)
                                <div class="lt-timeline-item">
                                    <span class="lt-timeline-dot"></span>
                                    <div class="lt-timeline-title">Remote Marketplace Inception</div>
                                    <div class="lt-timeline-time">{{ $order->api_created_at->format('d M Y, h:i A') }}
                                    </div>
                                </div>
                            @endif
                            @if ($order->api_updated_at)
                                <div class="lt-timeline-item">
                                    <span class="lt-timeline-dot"></span>
                                    <div class="lt-timeline-title">Gateway Synchronization Event</div>
                                    <div class="lt-timeline-time">{{ $order->api_updated_at->format('d M Y, h:i A') }}
                                    </div>
                                </div>
                            @endif
                            <div class="lt-timeline-item lt-timeline-item--active">
                                <span class="lt-timeline-dot lt-timeline-dot--active"></span>
                                <div class="lt-timeline-title text-emerald">Local Cluster Ingestion Commit</div>
                                <div class="lt-timeline-time">{{ $order->created_at->format('d M Y, h:i A') }}</div>
                            </div>
                        </div>
                    </div>
                </div>

            </div>


        </div>
    </div>
@endsection

@if ($manual)
@push('scripts')
<script>
(function () {
    const msg = document.getElementById('manual-msg');
    const pushBtn = document.getElementById('manual-push-btn');
    const checkBtn = document.getElementById('manual-check-btn');
    const csrf = "{{ csrf_token() }}";

    function show(text, ok) {
        msg.textContent = text;
        msg.style.color = ok ? '#15803d' : '#b91c1c';
    }

    function post(url, body) {
        return fetch(url, {
            method: 'POST',
            headers: {'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf},
            body: JSON.stringify(body || {})
        }).then(r => r.json().then(j => ({ok: r.ok, json: j})));
    }

    checkBtn.addEventListener('click', function () {
        checkBtn.disabled = true;
        post("{{ route('admin.g2g.orders.manual.check', $order->id) }}")
            .then(r => show(r.json.message, r.json.status === 'success'))
            .catch(() => show('Could not reach the server.', false))
            .finally(() => checkBtn.disabled = false);
    });

    pushBtn.addEventListener('click', function () {
        const codes = document.getElementById('manual-codes').value;
        if (!codes.trim()) { show('Enter the code first.', false); return; }
        if (!confirm('Send this code to {{ $manual['marketplace'] }} now? This delivers the order and cannot be undone.')) return;

        pushBtn.disabled = true;
        post("{{ route('admin.g2g.orders.manual.push', $order->id) }}", {codes: codes})
            .then(r => {
                show(r.json.message || 'Request failed.', r.ok);
                if (r.ok) { document.getElementById('manual-codes').value = ''; setTimeout(() => location.reload(), 1500); }
                else { pushBtn.disabled = false; }
            })
            .catch(() => { show('Could not reach the server.', false); pushBtn.disabled = false; });
    });
})();
</script>
@endpush
@endif
