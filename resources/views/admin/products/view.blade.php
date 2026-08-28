@extends('layouts.admin')
@section('title', 'View Product')
@section('content')
    <div class="main-card">
        @include('admin.partials.page-header', [
            'icon' => 'bi bi-bag',
            'title' => 'View Product',
            'subtitle' => 'Synchronized catalog database registry',
            'show_back' => true,
            'back_url' => route('admin.products.index'),
        ])
    </div>
    <div class="ultimate-workspace p-4 p-md-5 border border-light-subtle shadow-sm mt-3">
        <div class="card-body p-0">
            <div class="row g-5">
                <div class="col-lg-7 panel-divider">
                    <div class="mb-5">
                        <div class="saas-label">Product Name / Identifier</div>
                        <h1 class="fw-bold text-dark mb-4" style="font-size: 30px; letter-spacing: -0.02em;">
                            {{ $product->name }}</h1>

                        <div class="d-flex flex-wrap gap-2">
                            <div class="modern-pill">
                                <span
                                    class="dot-glow {{ $product->is_available ? 'dot-glow-success' : 'dot-glow-danger' }}"></span>
                                {{ $product->is_available ? 'Active Node' : 'Inactive Asset' }}
                            </div>

                            <div class="modern-pill">
                                <i
                                    class="{{ $product->is_virtual ? 'bi bi-cloud-check text-muted' : 'bi bi-box text-muted' }}"></i>
                                {{ $product->is_virtual ? 'Virtual Cloud Product' : 'Physical Asset' }}
                            </div>
                        </div>
                    </div>

                    <div class="row g-4 pt-4 border-top border-light-subtle">
                        <div class="col-sm-6">
                            <div class="saas-label">Manufacturer / Vendor</div>
                            <div class="fw-semibold text-dark fs-6 d-flex align-items-center gap-2">
                                <i class="bi bi-shield-check text-muted"></i> {{ $product->brand_name ?? 'N/A' }}
                            </div>
                        </div>

                        <div class="col-sm-6">
                            <div class="saas-label">System Category</div>
                            <div class="pt-1">
                                <span class="category-micro-badge">{{ $product->category }}</span>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="col-lg-5 ps-lg-5">

                    <div class="mb-5">
                        <div class="saas-label"><i class="bi bi-lightning border-0 p-0 text-primary"></i> Commercial Asset
                            Value</div>
                        <div class="mt-2">
                            <div class="price-vault">
                                <span class="vault-currency">{{ strtoupper($product->price_currency ?? 'EUR') }}</span>
                                <span class="vault-amount">{{ number_format($product->retail_value, 2) }}</span>
                            </div>
                        </div>
                    </div>

                    <div class="pt-4 border-top border-light-subtle">
                        <div class="saas-label mb-4">System Metrics</div>

                        <div class="metric-timeline">
                            <div class="timeline-node">
                                <div class="metric-title">RECORD INGESTED</div>
                                <div class="metric-time">
                                    {{ \Carbon\Carbon::parse($product->created_at)->format('d M Y, h:i A') }}
                                </div>
                            </div>

                            <div class="timeline-node timeline-node-active">
                                <div class="metric-title">LAST REFRESH SYNC</div>
                                <div class="metric-time">
                                    {{ \Carbon\Carbon::parse($product->updated_at)->format('d M Y, h:i A') }}
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection
