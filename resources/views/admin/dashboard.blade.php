@extends('layouts.admin')
@section('title', 'Dashboard | DGVault')
@section('content')

    <div class="row g-4">
        <div class="col-xl-3 col-sm-6">
            <div class="card border-0 rounded-4 shadow-sm h-100 transition-hover kpi-card"
                style="background: linear-gradient(135deg, rgba(99,102,241,.10), rgba(99,102,241,.02));">
                <div class="card-body p-4">
                    <div class="d-flex align-items-center gap-2 mb-3">
                        <div class="d-flex align-items-center justify-content-center rounded-3 text-white"
                            style="width:34px;height:34px;background:#6366f1;font-size:1rem;">
                            <i class="bi bi-building"></i>
                        </div>
                        <span class="fw-semibold text-secondary text-sm">Connected Suppliers</span>
                    </div>
                    <h2 class="fw-black text-dark mb-2" style="letter-spacing:-0.02em;">{{ number_format($totalSuppliers) }}
                    </h2>
                </div>
            </div>
        </div>

        <div class="col-xl-3 col-sm-6">
            <div class="card border-0 rounded-4 shadow-sm h-100 transition-hover kpi-card"
                style="background: linear-gradient(135deg, rgba(139,92,246,.10), rgba(139,92,246,.02));">
                <div class="card-body p-4">
                    <div class="d-flex align-items-center gap-2 mb-3">
                        <div class="d-flex align-items-center justify-content-center rounded-3 text-white"
                            style="width:34px;height:34px;background:#8b5cf6;font-size:1rem;">
                            <i class="bi bi-box-seam"></i>
                        </div>
                        <span class="fw-semibold text-secondary text-sm">Catalogue Products</span>
                    </div>
                    <h2 class="fw-black text-dark mb-2" style="letter-spacing:-0.02em;">{{ number_format($totalProducts) }}
                    </h2>
                    <div class="text-muted" style="font-size: 0.72rem;">
                        Every product row, regardless of whether a supplier currently offers it.
                    </div>
                </div>
            </div>
        </div>

        <div class="col-xl-3 col-sm-6">
            <div class="card border-0 rounded-4 shadow-sm h-100 transition-hover kpi-card"
                style="background: linear-gradient(135deg, rgba(239,68,68,.10), rgba(239,68,68,.02));">
                <div class="card-body p-4">
                    <div class="d-flex align-items-center gap-2 mb-3">
                        <div class="d-flex align-items-center justify-content-center rounded-3 text-white"
                            style="width:34px;height:34px;background:#ef4444;font-size:1rem;">
                            <i class="bi bi-bag"></i>
                        </div>
                        <span class="fw-semibold text-secondary text-sm">Marketplace Orders</span>
                    </div>
                    <h2 class="fw-black text-dark mb-2" style="letter-spacing:-0.02em;">{{ number_format($totalG2GOrders) }}
                    </h2>
                </div>
            </div>
        </div>

        <div class="col-xl-3 col-sm-6">
            <div class="card border-0 rounded-4 shadow-sm h-100 transition-hover kpi-card"
                style="background: linear-gradient(135deg, rgba(99,102,241,.10), rgba(99,102,241,.02));">
                <div class="card-body p-4">
                    <div class="d-flex align-items-center gap-2 mb-3">
                        <div class="d-flex align-items-center justify-content-center rounded-3 text-white"
                            style="width:34px;height:34px;background:#6366f1;font-size:1rem;">
                            <i class="bi bi-bag"></i>
                        </div>
                        <span class="fw-semibold text-secondary text-sm">Supplier Purchases</span>
                    </div>
                    <h2 class="fw-black text-dark mb-2" style="letter-spacing:-0.02em;">
                        {{ number_format($totalRelogradeOrders) }}
                    </h2>
                </div>
            </div>
        </div>

        <div class="col-xl-3 col-sm-6">
            <div class="card border-0 rounded-4 shadow-sm h-100 transition-hover kpi-card"
                style="background: linear-gradient(135deg, rgba(16,185,129,.10), rgba(16,185,129,.02));">
                <div class="card-body p-4">
                    <div class="d-flex align-items-center gap-2 mb-3">
                        <div class="d-flex align-items-center justify-content-center rounded-3 text-white"
                            style="width:34px;height:34px;background:#10b981;font-size:1rem;">
                            <i class="bi bi-tags"></i>
                        </div>
                        <span class="fw-semibold text-secondary text-sm">Live Offers</span>
                    </div>
                    <h2 class="fw-black text-dark mb-2" style="letter-spacing:-0.02em;">
                        {{ number_format($totalG2GOffers) }}
                    </h2>
                </div>
            </div>
        </div>

    </div>


    {{--
        Operational figures the old dashboard had no place for.

        Listings are shown per marketplace rather than as one total because the
        whole model is that each is enabled separately, so a combined number would
        hide the decision being made. Unsourced products are surfaced because a
        catalogue quietly containing items nobody supplies overstates what can
        actually be sold.
    --}}
    <div class="row g-3 mt-1">
        @foreach (['g2g' => 'G2G', 'g2a' => 'G2A'] as $mk => $label)
            <div class="col-xl-3 col-sm-6">
                <div class="card border-0 rounded-4 shadow-sm h-100 kpi-card"
                    style="background: linear-gradient(135deg, rgba(99,102,241,.10), rgba(99,102,241,.02));">
                    <div class="card-body p-4">
                        <div class="d-flex align-items-center gap-2 mb-3">
                            <div class="d-flex align-items-center justify-content-center rounded-3 text-white"
                                style="width:34px;height:34px;background:#6366f1;font-size:1rem;">
                                <i class="bi bi-shop"></i>
                            </div>
                            <span class="fw-semibold text-secondary text-sm">Listed on {{ $label }}</span>
                        </div>
                        <h2 class="fw-black text-dark mb-0" style="letter-spacing:-0.02em;">
                            {{ number_format($listingsByMarketplace[$mk] ?? 0) }}
                        </h2>
                    </div>
                </div>
            </div>
        @endforeach

        <div class="col-xl-3 col-sm-6">
            <div class="card border-0 rounded-4 shadow-sm h-100 kpi-card"
                style="background: linear-gradient(135deg, rgba(245,158,11,.10), rgba(245,158,11,.02));">
                <div class="card-body p-4">
                    <div class="d-flex align-items-center gap-2 mb-3">
                        <div class="d-flex align-items-center justify-content-center rounded-3 text-white"
                            style="width:34px;height:34px;background:#f59e0b;font-size:1rem;">
                            <i class="bi bi-box"></i>
                        </div>
                        <span class="fw-semibold text-secondary text-sm">No Active Supplier Offer</span>
                    </div>
                    <h2 class="fw-black text-dark mb-0" style="letter-spacing:-0.02em;">
                        {{ number_format($unsourcedProducts) }}
                    </h2>
                    <div class="text-muted mt-1" style="font-size: 0.72rem;">
                        No supplier offer that is currently in stock and not paused -- see
                        <a href="{{ route('admin.suppliers.status.index') }}">Integrations</a> for how many have
                        no supplier offer at all.
                    </div>
                </div>
            </div>
        </div>

        <div class="col-xl-3 col-sm-6">
            <a href="{{ route('admin.alerts.index') }}" class="text-decoration-none">
                <div class="card border-0 rounded-4 shadow-sm h-100 kpi-card"
                    style="background: linear-gradient(135deg, rgba(239,68,68,.10), rgba(239,68,68,.02));">
                    <div class="card-body p-4">
                        <div class="d-flex align-items-center gap-2 mb-3">
                            <div class="d-flex align-items-center justify-content-center rounded-3 text-white"
                                style="width:34px;height:34px;background:#ef4444;font-size:1rem;">
                                <i class="bi bi-exclamation-triangle"></i>
                            </div>
                            <span class="fw-semibold text-secondary text-sm">Open Alerts</span>
                        </div>
                        <h2 class="fw-black text-dark mb-0" style="letter-spacing:-0.02em;">
                            {{ number_format($openAlerts) }}
                        </h2>
                    </div>
                </div>
            </a>
        </div>

        {{-- Overdue and needs checking --}}
        <div class="col-xl-3 col-sm-6">
            <div class="card border-0 rounded-4 shadow-sm h-100 kpi-card"
                style="background: linear-gradient(135deg, rgba(239,68,68,.10), rgba(239,68,68,.02));">
                <div class="card-body p-4">
                    <div class="d-flex align-items-center gap-2 mb-3">
                        <div class="d-flex align-items-center justify-content-center rounded-3 text-white"
                            style="width:34px;height:34px;background:#ef4444;font-size:1rem;">
                            <i class="bi bi-clock-history"></i>
                        </div>
                        <span class="fw-semibold text-secondary text-sm">Overdue Orders</span>
                    </div>
                    <h2 class="fw-black text-dark mb-0" style="letter-spacing:-0.02em;">
                        {{ number_format($overdueCounts['overdue'] ?? 0) }}
                    </h2>
                </div>
            </div>
        </div>

        <div class="col-xl-3 col-sm-6">
            <div class="card border-0 rounded-4 shadow-sm h-100 kpi-card"
                style="background: linear-gradient(135deg, rgba(245,158,11,.10), rgba(245,158,11,.02));">
                <div class="card-body p-4">
                    <div class="d-flex align-items-center gap-2 mb-3">
                        <div class="d-flex align-items-center justify-content-center rounded-3 text-white"
                            style="width:34px;height:34px;background:#f59e0b;font-size:1rem;">
                            <i class="bi bi-question-circle"></i>
                        </div>
                        <span class="fw-semibold text-secondary text-sm">Needs Checking</span>
                    </div>
                    <h2 class="fw-black text-dark mb-0" style="letter-spacing:-0.02em;">
                        {{ number_format($overdueCounts['needs_checking'] ?? 0) }}
                    </h2>
                </div>
            </div>
        </div>

        <div class="col-xl-3 col-sm-6">
            <div class="card border-0 rounded-4 shadow-sm h-100 kpi-card"
                style="background: linear-gradient(135deg, rgba(139,92,246,.10), rgba(139,92,246,.02));">
                <div class="card-body p-4">
                    <div class="d-flex align-items-center gap-2 mb-3">
                        <div class="d-flex align-items-center justify-content-center rounded-3 text-white"
                            style="width:34px;height:34px;background:#8b5cf6;font-size:1rem;">
                            <i class="bi bi-lightning"></i>
                        </div>
                        <span class="fw-semibold text-secondary text-sm">Stuck Claims</span>
                    </div>
                    <h2 class="fw-black text-dark mb-0" style="letter-spacing:-0.02em;">
                        {{ number_format($overdueCounts['stuck_claims'] ?? 0) }}
                    </h2>
                </div>
            </div>
        </div>
    </div>

    <div class="row mt-3 mb-3">
        <div class="col-12">
            <div class="card border-0 rounded-4 vault-card overflow-hidden">
                <div class="position-absolute top-0 end-0 p-3 opacity-25" style="pointer-events: none;">
                    <i class="bi bi-shield-lock"
                        style="font-size: 8rem; color: #4338ca; transform: rotate(15deg) translate(30px, -30px); display: block;"></i>
                </div>

                <div class="card-body p-3 px-4 position-relative z-1">
                    @php
                        /*
                         * Every connected supplier wallet, not just Relograde.
                         *
                         * This previously read one supplier and three fixed
                         * currencies, so the other suppliers' money was invisible.
                         * Grouped by supplier because that is how it is topped up
                         * and spent.
                         */
                        $walletsBySupplier = \App\Models\SupplierBalanceRecord::orderBy('supplier_key')
                            ->orderBy('currency')
                            ->get()
                            ->groupBy('supplier_key');
                    @endphp

                    <div class="row align-items-center g-3" id="supplier-balance-container">

                        <div class="col-xl-3 col-md-12 d-flex align-items-center gap-3">
                            <div class="neon-dot"></div>
                            <div>
                                <h6 class="fw-bold text-white mb-0 text-uppercase"
                                    style="letter-spacing: 1px; font-size: 0.85rem;">Supplier Balances</h6>
                                <small style="color: #94a3b8; font-size: 0.7rem;">
                                    {{ $walletsBySupplier->count() }} supplier{{ $walletsBySupplier->count() === 1 ? '' : 's' }} connected
                                </small>
                            </div>
                        </div>

                        <div class="col-xl-9 col-md-12">
                            @if ($walletsBySupplier->isEmpty())
                                <div class="glass-currency p-3 text-center" style="color:#94a3b8; font-size:0.8rem;">
                                    No balances recorded yet. They appear after the hourly balance check runs.
                                </div>
                            @else
                                <div class="d-flex flex-wrap gap-2">
                                    @foreach ($walletsBySupplier as $supplierKey => $wallets)
                                        <div class="glass-currency p-2 px-3" style="min-width: 190px;">
                                            <div class="d-flex align-items-center justify-content-between mb-1">
                                                <span class="fw-semibold text-white" style="font-size: 0.78rem;">
                                                    {{ ucfirst($supplierKey) }}
                                                </span>
                                                @if ($wallets->first()->is_sandbox)
                                                    {{-- Test money must never be mistaken for real money. --}}
                                                    <span class="badge bg-warning text-dark" style="font-size:0.55rem;">SANDBOX</span>
                                                @elseif ($wallets->first()->isStale())
                                                    <span class="badge bg-secondary" style="font-size:0.55rem;" title="Last checked {{ $wallets->first()->checked_at?->diffForHumans() ?? 'never' }}">STALE</span>
                                                @endif
                                            </div>
                                            @foreach ($wallets as $wallet)
                                                <div class="d-flex justify-content-between align-items-center">
                                                    <span style="color:#94a3b8; font-size:0.72rem;">{{ $wallet->currency }}</span>
                                                    <span class="fw-bold text-white" style="font-size:0.92rem;">
                                                        {{ number_format((float) $wallet->amount, 2) }}
                                                    </span>
                                                </div>
                                            @endforeach
                                        </div>
                                    @endforeach
                                </div>
                            @endif
                        </div>

                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="row g-4">
        <div class="col-xl-12">
            <div class="card border-0 rounded-4 shadow-sm bg-white h-100">
                <div class="card-body p-4">

                    <div class="d-flex justify-content-between align-items-start flex-wrap gap-3">
                        <h5 class="fw-bold text-dark mb-0">Order Overview</h5>

                        <div class="dropdown">
                            <button
                                class="btn btn-sm text-secondary fw-semibold border-0 rounded-3 px-3 py-2 d-flex align-items-center gap-2"
                                type="button" id="chartFilterBtn" data-bs-toggle="dropdown" aria-expanded="false"
                                style="background-color:#f8fafc;">
                                This Year <i class="bi bi-chevron-down ms-1" style="font-size: 10px;"></i>
                            </button>

                            <ul class="dropdown-menu dropdown-menu-end border-0 custom-chart-dropdown mt-2"
                                aria-labelledby="chartFilterBtn">
                                <li><a class="dropdown-item filter-chart text-sm" href="#"
                                        data-filter="today">Today</a></li>
                                <li><a class="dropdown-item filter-chart text-sm" href="#" data-filter="week">This
                                        Week</a></li>
                                <li><a class="dropdown-item filter-chart text-sm" href="#" data-filter="month">This
                                        Month</a></li>
                                <li><a class="dropdown-item filter-chart text-sm active" href="#"
                                        data-filter="year">This Year</a></li>
                            </ul>
                        </div>
                    </div>

                    <div class="d-flex gap-5 mt-4 mb-3 flex-wrap">
                        <div>
                            <span class="text-muted text-sm d-block mb-1">Completed Orders</span>
                            <div class="d-flex align-items-center gap-2">
                                <h4 id="totalSuccessfulCount" class="fw-black mb-0 text-dark">0</h4>
                                <span id="successTrendBadge" class="trend-badge text-muted"><i
                                        class="bi bi-dash"></i>0%</span>
                            </div>
                        </div>
                        <div>
                            <span class="text-muted text-sm d-block mb-1">Pending/Cancelled</span>
                            <div class="d-flex align-items-center gap-2">
                                <h4 id="totalFailedCount" class="fw-black mb-0 text-dark">0</h4>
                                <span id="failTrendBadge" class="trend-badge text-muted"><i
                                        class="bi bi-dash"></i>0%</span>
                            </div>
                        </div>
                    </div>

                    <div style="height:240px;">
                        <canvas id="syncOverviewChart"></canvas>
                    </div>
                </div>
            </div>
        </div>

        {{-- <div class="col-xl-4">
            <div class="card border-0 rounded-4 shadow-sm bg-white h-100">
                <div class="card-body p-4">
                    <h5 class="fw-bold text-dark mb-4">System Statistics</h5>

                    <div class="d-flex justify-content-between align-items-center mb-4">
                        <div>
                            <span class="text-muted text-sm d-block mb-1">Sync Success Rate</span>
                            <h4 class="fw-black mb-0 text-dark">94%</h4>
                        </div>
                        <div style="width:90px;height:55px;position:relative;">
                            <canvas id="gaugeChart"></canvas>
                            <div class="gauge-icon"><i class="bi bi-check-lg"></i></div>
                        </div>
                    </div>

                    <hr class="my-3" style="border-color:#f1f5f9;">

                    <div class="d-flex justify-content-between align-items-center mb-4">
                        <div>
                            <span class="text-muted text-sm d-block mb-1">API Calls Today</span>
                            <h4 class="fw-black mb-0 text-dark">3.2k</h4>
                        </div>
                        <div style="width:100px;height:50px;">
                            <canvas id="sparklineChart"></canvas>
                        </div>
                    </div>

                    <hr class="my-3" style="border-color:#f1f5f9;">

                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <span class="text-muted text-sm d-block mb-1">Today's New Listings</span>
                            <h4 class="fw-black mb-0 text-dark">62</h4>
                        </div>
                        <div style="width:90px;height:50px;">
                            <canvas id="todayBarChart"></canvas>
                        </div>
                    </div>
                </div>
            </div>
        </div> --}}
    </div>

    {{-- <div class="row g-4 mt-2 mb-4">
        <div class="col-xl-3 col-lg-4">
            <div class="card border-0 rounded-4 bg-white p-4 h-100 shadow-xs d-flex flex-column justify-content-between">
                <div>
                    <div class="d-flex align-items-center gap-2 mb-3">
                        <div class="asset-icon bg-primary bg-opacity-10 text-primary">
                            <i class="bi bi-shop"></i>
                        </div>
                        <div>
                            <h6 class="fw-bold text-dark mb-0 text-truncate">
                                {{ $store->store_name ?? 'G2G Merchant' }}
                            </h6>
                            <small class="text-muted fs-xs d-block">ID: {{ $store->store_id ?? 'N/A' }}</small>
                        </div>
                    </div>

                    <div class="row g-2 text-center mb-3">
                        <div class="col-6">
                            <div class="p-2 rounded-3" style="background-color: #f8fafc; border: 1px solid #f1f5f9;">
                                <span class="text-muted d-block text-uppercase tracking-wider"
                                    style="font-size: 0.6rem; font-weight: 700;">Followers</span>
                                <span
                                    class="fw-bold text-dark text-sm">{{ isset($store) ? number_format($store->followers) : '0' }}</span>
                            </div>
                        </div>
                        <div class="col-6">
                            <div class="p-2 rounded-3" style="background-color: #f8fafc; border: 1px solid #f1f5f9;">
                                <span class="text-muted d-block text-uppercase tracking-wider"
                                    style="font-size: 0.6rem; font-weight: 700;">Following</span>
                                <span
                                    class="fw-bold text-dark text-sm">{{ isset($store) ? number_format($store->following) : '0' }}</span>
                            </div>
                        </div>
                    </div>

                    <div class="d-flex flex-column gap-2">
                        <div class="p-2 rounded-3 d-flex justify-content-between align-items-center"
                            style="background-color: #f8fafc;">
                            <span class="text-xs fw-semibold text-secondary">Member Status</span>
                            <span
                                class="badge bg-success bg-opacity-10 text-success rounded-pill px-2.5 py-1 fw-bold fs-xs">
                                {{ isset($store) ? str_replace('Account: ', '', $store->member_since) : 'Active' }}
                            </span>
                        </div>
                        <div class="p-2 rounded-3 d-flex justify-content-between align-items-center"
                            style="background-color: #f8fafc;">
                            <span class="text-xs fw-semibold text-secondary">Delivery Rate</span>
                            <span class="badge bg-info bg-opacity-10 text-info rounded-pill px-2.5 py-1 fw-bold fs-xs">
                                {{ isset($store) ? str_replace('Seller: ', '', $store->successful_delivery) : 'Active' }}
                            </span>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-xl-3 col-lg-4">
            <div class="card border-0 rounded-4 shadow-sm bg-white h-100">
                <div class="card-body p-4">
                    <h6 class="fw-bold text-dark mb-3">Listings Breakdown</h6>
                    <div class="position-relative" style="height:200px;">
                        <canvas id="portfolioChart"></canvas>
                        <div class="portfolio-center">
                            <span class="text-muted fs-xs fw-bold text-uppercase d-block">Total</span>
                            <h4 class="fw-black mb-0 text-dark">845</h4>
                        </div>
                    </div>
                    <div class="d-flex justify-content-center gap-4 mt-3">
                        <span class="legend-item"><span class="legend-dot" style="background:#6366f1;"></span>Active
                            65%</span>
                        <span class="legend-item"><span class="legend-dot" style="background:#f59e0b;"></span>Draft
                            35%</span>
                    </div>
                </div>
            </div>
        </div> --}}
    {{-- 
        <div class="col-xl-6 col-lg-4">
            <div class="card border-0 rounded-4 shadow-sm bg-white h-100">
                <div class="card-body p-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="fw-bold text-dark mb-0">Recent Activities</h6>
                        <a href="#" class="text-primary fw-bold text-sm text-decoration-none">View All <i
                                class="bi bi-arrow-right"></i></a>
                    </div>

                    <div class="table-responsive">
                        <table class="table modern-dashboard-table align-middle mb-0">
                            <thead>
                                <tr>
                                    <th class="text-uppercase text-xs text-muted fw-bold">Activity</th>
                                    <th class="text-uppercase text-xs text-muted fw-bold">Items</th>
                                    <th class="text-uppercase text-xs text-muted fw-bold">Date</th>
                                    <th class="text-uppercase text-xs text-muted fw-bold text-end">Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr>
                                    <td>
                                        <span class="d-flex align-items-center gap-2">
                                            <span
                                                class="d-flex align-items-center justify-content-center rounded-3 bg-light-success text-success"
                                                style="width:30px;height:30px;min-width:30px;font-size:0.85rem;">
                                                <i class="bi bi-arrow-repeat"></i>
                                            </span>
                                            <span>
                                                <span class="fw-bold text-dark d-block">Inventory Sync</span>
                                                <span class="text-muted fs-xs">Relograde &rarr; G2G</span>
                                            </span>
                                        </span>
                                    </td>
                                    <td class="text-sm fw-medium text-secondary">1,500 SKUs</td>
                                    <td class="text-sm fw-medium text-secondary">30 May 2026</td>
                                    <td class="text-end">
                                        <span class="modern-status-tag status-active-tag ms-auto">
                                            <span class="status-tag-dot"></span>Success
                                        </span>
                                    </td>
                                </tr>
                                <tr>
                                    <td>
                                        <span class="d-flex align-items-center gap-2">
                                            <span
                                                class="d-flex align-items-center justify-content-center rounded-3 bg-light-warning text-warning"
                                                style="width:30px;height:30px;min-width:30px;font-size:0.85rem;">
                                                <i class="bi bi-tag-fill"></i>
                                            </span>
                                            <span>
                                                <span class="fw-bold text-dark d-block">Price Sync</span>
                                                <span class="text-muted fs-xs">Pricing Rules Engine</span>
                                            </span>
                                        </span>
                                    </td>
                                    <td class="text-sm fw-medium text-secondary">845 Listings</td>
                                    <td class="text-sm fw-medium text-secondary">30 May 2026</td>
                                    <td class="text-end">
                                        <span class="modern-status-tag status-pending-tag ms-auto">
                                            <span class="status-tag-dot"></span>Pending
                                        </span>
                                    </td>
                                </tr>
                                <tr>
                                    <td>
                                        <span class="d-flex align-items-center gap-2">
                                            <span
                                                class="d-flex align-items-center justify-content-center rounded-3 bg-light-danger text-danger"
                                                style="width:30px;height:30px;min-width:30px;font-size:0.85rem;">
                                                <i class="bi bi-box-seam"></i>
                                            </span>
                                            <span>
                                                <span class="fw-bold text-dark d-block">Catalog Import</span>
                                                <span class="text-muted fs-xs">Supplier Feed</span>
                                            </span>
                                        </span>
                                    </td>
                                    <td class="text-sm fw-medium text-secondary">320 SKUs</td>
                                    <td class="text-sm fw-medium text-secondary">30 May 2026</td>
                                    <td class="text-end">
                                        <span class="modern-status-tag status-danger-tag ms-auto">
                                            <span class="status-tag-dot"></span>Failed
                                        </span>
                                    </td>
                                </tr>
                                <tr>
                                    <td>
                                        <span class="d-flex align-items-center gap-2">
                                            <span
                                                class="d-flex align-items-center justify-content-center rounded-3 bg-light-primary text-primary"
                                                style="width:30px;height:30px;min-width:30px;font-size:0.85rem;">
                                                <i class="bi bi-cloud-check-fill"></i>
                                            </span>
                                            <span>
                                                <span class="fw-bold text-dark d-block">Order Sync</span>
                                                <span class="text-muted fs-xs">G2G Orders API</span>
                                            </span>
                                        </span>
                                    </td>
                                    <td class="text-sm fw-medium text-secondary">12 Orders</td>
                                    <td class="text-sm fw-medium text-secondary">29 May 2026</td>
                                    <td class="text-end">
                                        <span class="modern-status-tag status-active-tag ms-auto">
                                            <span class="status-tag-dot"></span>Success
                                        </span>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div> --}}

    </div>
@endsection


@push('scripts')
    <script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.min.js"></script>
    <script>
        document.addEventListener('DOMContentLoaded', function() {

            /*
             * Balances are rendered server-side per supplier now, so a websocket
             * push cannot patch three fixed currency boxes that no longer exist.
             * It highlights the panel and pulls fresh figures on the next load
             * instead of silently updating nothing, which is what the old
             * per-currency code had started doing once the widget was rebuilt.
             */
            function updateLiveBalanceUI(balances) {
                const container = document.getElementById('supplier-balance-container');
                if (!container) return;

                container.classList.add('animate__animated', 'animate__pulse');
                setTimeout(() => container.classList.remove('animate__animated', 'animate__pulse'), 1000);
            }

            fetch("{{ route('admin.relograde.balance') }}")
                .then(response => response.json())
                .then(res => {
                    if (res.success) {
                        updateLiveBalanceUI(res.data);
                    }
                })
                .catch(() => {
                    /* A supplier being unreachable is not worth a console error on
                       every dashboard load. The panel shows what was last recorded. */
                });

            if (typeof window.Echo !== 'undefined') {
                window.Echo.channel('g2g-orders-channel')
                    .listen('.g2g.order.event', (e) => {
                        console.log("Live Websocket Signal:", e.data);
                        if (e.data.relograde_balances && e.data.relograde_balances.length > 0) {
                            updateLiveBalanceUI(e.data.relograde_balances);
                        }
                    });
            }
        });

        document.addEventListener('DOMContentLoaded', function() {

            const overviewCtx = document.getElementById('syncOverviewChart');
            let syncChart;

            if (overviewCtx) {
                syncChart = new Chart(overviewCtx, {
                    type: 'bar',
                    data: {
                        labels: [],
                        datasets: [{
                                label: 'Completed Orders',
                                data: [],
                                backgroundColor: '#6366f1',
                                borderRadius: 6,
                                maxBarThickness: 10,
                            },
                            {
                                label: 'Pending/Cancelled',
                                data: [],
                                backgroundColor: '#f97316',
                                borderRadius: 6,
                                maxBarThickness: 10,
                            }
                        ]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        plugins: {
                            legend: {
                                display: false
                            },
                            tooltip: {
                                callbacks: {
                                    label: function(context) {
                                        let label = context.dataset.label || '';
                                        if (label) {
                                            label += ': ';
                                        }
                                        if (context.parsed.y !== null) {
                                            label += Math.abs(context.parsed.y);
                                        }
                                        return label;
                                    }
                                }
                            }
                        },
                        scales: {
                            x: {
                                grid: {
                                    display: false
                                }
                            },
                            y: {
                                grid: {
                                    color: '#f1f5f9'
                                },
                                ticks: {
                                    callback: (v) => (v === 0 ? '0' : (Math.abs(v) >= 1000 ? (Math.abs(v) /
                                        1000) + 'k' : Math.abs(v)))
                                }
                            }
                        }
                    }
                });
            }

            const filterItems = document.querySelectorAll('.filter-chart');
            const filterBtn = document.getElementById('chartFilterBtn');

            const chartFilterUrl = "{{ route('admin.dashboard.chart.filter') }}";

            fetchChartData('year');

            filterItems.forEach(item => {
                item.addEventListener('click', function(e) {
                    e.preventDefault();

                    filterItems.forEach(el => el.classList.remove('active'));
                    this.classList.add('active');

                    const filterValue = this.getAttribute('data-filter');

                    filterBtn.innerHTML =
                        `${this.innerText} <i class="bi bi-chevron-down ms-1" style="font-size: 10px;"></i>`;

                    fetchChartData(filterValue);
                });
            });

            function fetchChartData(filterValue) {
                fetch(`${chartFilterUrl}?filter=${filterValue}`)
                    .then(response => response.json())
                    .then(data => {
                        document.getElementById('totalSuccessfulCount').innerText = data.totalSuccessful;
                        document.getElementById('totalFailedCount').innerText = data.totalFailed;

                        updateTrendBadge('successTrendBadge', data.successTrend, true);
                        updateTrendBadge('failTrendBadge', data.failTrend, false);

                        if (syncChart) {
                            syncChart.data.labels = data.labels;
                            syncChart.data.datasets[0].data = data.successData;
                            syncChart.data.datasets[1].data = data.failData;
                            syncChart.update();
                        }
                    })
                    .catch(error => console.error('Error fetching chart data:', error));
            }

            function updateTrendBadge(elementId, trendValue, isPositiveGood) {
                const badge = document.getElementById(elementId);
                if (!badge) return;

                badge.className = 'trend-badge';

                if (trendValue > 0) {
                    let cssClass = isPositiveGood ? 'text-success bg-success-subtle' :
                        'text-danger bg-danger-subtle';
                    badge.className = `trend-badge ${cssClass} px-2 py-1 rounded-pill text-xs fw-bold`;
                    badge.innerHTML = `<i class="bi bi-arrow-up-short"></i>${trendValue}%`;
                } else if (trendValue < 0) {
                    let cssClass = isPositiveGood ? 'text-danger bg-danger-subtle' :
                        'text-success bg-success-subtle';
                    badge.className = `trend-badge ${cssClass} px-2 py-1 rounded-pill text-xs fw-bold`;
                    badge.innerHTML = `<i class="bi bi-arrow-down-short"></i>${Math.abs(trendValue)}%`;
                } else {
                    badge.className = 'trend-badge text-secondary bg-light px-2 py-1 rounded-pill text-xs fw-bold';
                    badge.innerHTML = `<i class="bi bi-dash"></i>0%`;
                }
            }

            const gaugeCtx = document.getElementById('gaugeChart');
            if (gaugeCtx) {
                new Chart(gaugeCtx, {
                    type: 'doughnut',
                    data: {
                        datasets: [{
                            data: [94, 6],
                            backgroundColor: ['#6366f1', '#f1f5f9'],
                            borderWidth: 0,
                        }]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        circumference: 180,
                        rotation: -90,
                        cutout: '75%',
                        plugins: {
                            legend: {
                                display: false
                            },
                            tooltip: {
                                enabled: false
                            }
                        }
                    }
                });
            }

            const sparkCtx = document.getElementById('sparklineChart');
            if (sparkCtx) {
                new Chart(sparkCtx, {
                    type: 'line',
                    data: {
                        labels: Array.from({
                            length: 14
                        }, (_, i) => i),
                        datasets: [{
                            data: [4, 6, 5, 8, 6, 9, 7, 10, 8, 11, 9, 12, 10, 13],
                            borderColor: '#f97316',
                            backgroundColor: 'rgba(249,115,22,0.08)',
                            fill: true,
                            tension: 0.4,
                            pointRadius: 0,
                            borderWidth: 2,
                        }]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        plugins: {
                            legend: {
                                display: false
                            },
                            tooltip: {
                                enabled: false
                            }
                        },
                        scales: {
                            x: {
                                display: false
                            },
                            y: {
                                display: false
                            }
                        }
                    }
                });
            }

            const todayCtx = document.getElementById('todayBarChart');
            if (todayCtx) {
                new Chart(todayCtx, {
                    type: 'bar',
                    data: {
                        labels: ['Mon', 'Tue', 'Wed', 'Thu', 'Fri'],
                        datasets: [{
                            data: [6, 10, 14, 9, 22],
                            backgroundColor: ['#e2e8f0', '#e2e8f0', '#e2e8f0', '#e2e8f0',
                                '#10b981'
                            ],
                            borderRadius: 4,
                            maxBarThickness: 10,
                        }]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        plugins: {
                            legend: {
                                display: false
                            },
                            tooltip: {
                                enabled: false
                            }
                        },
                        scales: {
                            x: {
                                display: false
                            },
                            y: {
                                display: false
                            }
                        }
                    }
                });
            }

            const portfolioCtx = document.getElementById('portfolioChart');
            if (portfolioCtx) {
                new Chart(portfolioCtx, {
                    type: 'doughnut',
                    data: {
                        labels: ['Active', 'Draft'],
                        datasets: [{
                            data: [65, 35],
                            backgroundColor: ['#6366f1', '#f59e0b'],
                            borderWidth: 0,
                            hoverOffset: 6,
                        }]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        cutout: '70%',
                        plugins: {
                            legend: {
                                display: false
                            },
                            tooltip: {
                                callbacks: {
                                    label: (ctx) => ` ${ctx.label}: ${ctx.parsed}%`
                                }
                            }
                        }
                    }
                });
            }

        });
    </script>
@endpush
