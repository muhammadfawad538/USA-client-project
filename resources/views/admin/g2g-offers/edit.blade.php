@extends('layouts.admin')
@section('title', 'Edit Offer')
@section('content')
    <div class="main-card">
        @include('admin.partials.page-header', [
            'icon' => 'bi bi-tag',
            'title' => 'Edit G2G Offer Spec',
            'subtitle' => 'Modify live prices, stock controls, wholesale matrices and target territories.',
            'show_back' => true,
            'back_url' => route('admin.g2g.offers.index'),
        ])
    </div>

    <div class="row justify-content-center mt-3">
        <div class="col-xl-12 col-lg-12">
            @if (session('error'))
                <div class="alert alert-danger border-0 shadow-sm rounded-3 mb-4">
                    <i class="ti ti-alert-circle me-2 fs-5 align-middle"></i>{{ session('error') }}
                </div>
            @endif

            {{-- Banner when offer has no attributes --}}
            @if (empty($offer->offer_attributes))
                <div class="alert alert-warning border-0 shadow-sm rounded-3 mb-4 d-flex align-items-center justify-content-between">
                    <div class="d-flex align-items-center gap-3">
                        <i class="ti ti-alert-hexagon fs-4 text-warning"></i>
                        <div>
                            <h6 class="fw-bold mb-1">Attributes missing</h6>
                            <p class="mb-0 text-muted small">
                                This offer has no G2G attributes recorded. You can still save price, stock, and other local changes — they will be stored locally and the price override will persist for future syncs.
                                Changes <strong>will not be pushed live to G2G</strong> until attributes are resolved (re-run the product sync for this offer).
                            </p>
                        </div>
                    </div>
                    <span class="badge bg-warning-subtle text-warning fw-semibold px-3 py-2 fs-6">Local-only mode</span>
                </div>
            @endif

            <form id="offerForm" action="{{ route('admin.g2g.offers.update', $offer->id) }}" method="POST"
                isReload="{{ route('admin.g2g.offers.index') }}">
                @csrf
                @method('PATCH')

                <input type="hidden" name="offer_attributes_json"
                    value="{{ is_array($offer->offer_attributes) ? json_encode($offer->offer_attributes) : $offer->offer_attributes }}">
                <input type="hidden" name="delivery_method_ids_json"
                    value="{{ is_array($offer->delivery_method_ids) ? json_encode($offer->delivery_method_ids) : $offer->delivery_method_ids }}">

                <div class="row justify-content-center mt-3">
                    <div class="col-xl-12 col-lg-12">
                        @if (session('error'))
                            <div class="alert alert-danger border-0 shadow-sm rounded-3 mb-4">
                                <i class="ti ti-alert-circle me-2 fs-5 align-middle"></i>{{ session('error') }}
                            </div>
                        @endif

                        <form id="offerForm" action="{{ route('admin.g2g.offers.update', $offer->id) }}" method="POST"
                            isReload="{{ route('admin.g2g.offers.index') }}">
                            @csrf
                            @method('PATCH')

                            <input type="hidden" name="offer_attributes_json"
                                value="{{ is_array($offer->offer_attributes) ? json_encode($offer->offer_attributes) : $offer->offer_attributes }}">
                            <input type="hidden" name="delivery_method_ids_json"
                                value="{{ is_array($offer->delivery_method_ids) ? json_encode($offer->delivery_method_ids) : $offer->delivery_method_ids }}">

                            <div class="row g-4">
                                <div class="col-lg-8">
                                    <div class="card border-0 shadow-sm rounded-4 p-4 bg-white mb-4">
                                        <div class="d-flex align-items-center gap-2 mb-4 border-bottom pb-3">
                                            <div class="p-2 bg-info-subtle text-info rounded-3">
                                                <i class="ti ti-file-text fs-5 d-block"></i>
                                            </div>
                                            <h5 class="fw-bold mb-0 text-dark saas-card-title">G2G Market Content</h5>
                                        </div>
                                        <div class="row g-3">
                                            <div class="col-12">
                                                <label class="form-label saas-label required-asterisk">Offer Alternative
                                                    Title</label>
                                                <input type="text" name="offer_title" class="form-control saas-input"
                                                    value="{{ old('offer_title', $offer->offer_title) }}"
                                                    placeholder="Enter market offer custom title">
                                            </div>
                                            <div class="col-12">
                                                <label class="form-label saas-label required-asterisk">Offer Description /
                                                    Terms</label>
                                                <textarea name="description" class="form-control saas-input" shortcut="true" rows="3"
                                                    placeholder="Enter terms of service or delivery notes...">{{ old('description', $offer->description) }}</textarea>
                                            </div>
                                        </div>
                                    </div>

                                    <div class="card border-0 shadow-sm rounded-4 p-4 bg-white mb-4">
                                        <div
                                            class="d-flex align-items-center justify-content-between mb-3 border-bottom pb-3">
                                            <div class="d-flex align-items-center gap-2">
                                                <div class="p-2 bg-primary-subtle text-primary rounded-3">
                                                    <i class="ti ti-currency-dollar fs-5 d-block"></i>
                                                </div>
                                                <h5 class="fw-bold mb-0 text-dark saas-card-title">Pricing & Stock Metrics
                                                </h5>
                                            </div>
                                        </div>

                                        <div class="row g-3">
                                            <div class="col-md-3">
                                                <label class="form-label saas-label required-asterisk">Currency</label>
                                                <input type="text" name="currency"
                                                    class="form-control saas-input saas-input-readonly"
                                                    value="{{ old('currency', $offer->currency ?? 'USD') }}" readonly>
                                            </div>
                                            <div class="col-md-5">
                                                <label class="form-label saas-label required-asterisk">Unit Price</label>
                                                <input type="number" step="0.01" id="unit_price" name="unit_price"
                                                    class="form-control saas-input @error('unit_price') is-invalid @enderror"
                                                    value="{{ old('unit_price', $offer->unit_price) }}">
                                            </div>
                                            <div class="col-md-4">
                                                <label class="form-label saas-label required-asterisk">API Stock
                                                    (api_qty)</label>
                                                <input type="number" id="api_qty" name="api_qty"
                                                    class="form-control saas-input @error('api_qty') is-invalid @enderror"
                                                    value="{{ old('api_qty', $offer->api_qty ?? $offer->available_qty) }}">
                                            </div>
                                            <div class="col-md-6">
                                                <label class="form-label saas-label required-asterisk">Min Purchase Qty
                                                    (min_qty)</label>
                                                <input type="number" name="min_qty" class="form-control saas-input"
                                                    value="{{ old('min_qty', $offer->min_qty ?? 1) }}" min="1">
                                            </div>
                                            <div class="col-md-6">
                                                <label class="form-label saas-label required-asterisk">Low Stock Trigger
                                                    Qty</label>
                                                <input type="number" name="low_stock_alert_qty"
                                                    class="form-control saas-input"
                                                    value="{{ old('low_stock_alert_qty', $offer->low_stock_alert_qty ?? 2) }}"
                                                    min="0">
                                            </div>
                                        </div>
                                    </div>

                                    <div class="card border-0 shadow-sm rounded-4 p-4 bg-white mb-4">
                                        <div class="d-flex align-items-center gap-2 mb-3 border-bottom pb-3">
                                            <div class="p-2 bg-success-subtle text-success rounded-3">
                                                <i class="ti ti-building-store fs-5 d-block"></i>
                                            </div>
                                            <h5 class="fw-bold mb-0 text-dark saas-card-title">Wholesale Tiers Matrix <span
                                                    class="text-muted text-xs fw-normal">(Max 3 Items)</span></h5>
                                        </div>

                                        @for ($i = 0; $i < 3; $i++)
                                            @php $ws = $offer->wholesale_details[$i] ?? null; @endphp
                                            <div class="row g-2 mb-2 align-items-center">
                                                <div class="col-md-3">
                                                    <input type="number" name="wholesale_min[]"
                                                        class="form-control saas-input" placeholder="Min Qty"
                                                        value="{{ old('wholesale_min.' . $i, $ws['min'] ?? '') }}">
                                                </div>
                                                <div class="col-md-3">
                                                    <input type="number" name="wholesale_max[]"
                                                        class="form-control saas-input" placeholder="Max Qty"
                                                        value="{{ old('wholesale_max.' . $i, $ws['max'] ?? '') }}">
                                                </div>
                                                <div class="col-md-4">
                                                    <div class="input-group">
                                                        <span
                                                            class="input-group-text bg-white border-end-0 saas-input-prefix">$</span>
                                                        <input type="number" step="0.01" name="wholesale_price[]"
                                                            class="form-control saas-input saas-input-appended"
                                                            placeholder="Price"
                                                            value="{{ old('wholesale_price.' . $i, $ws['unit_price'] ?? '') }}">
                                                    </div>
                                                </div>
                                                <div class="col-md-2">
                                                    <span class="saas-tier-badge">Tier {{ $i + 1 }}</span>
                                                </div>
                                            </div>
                                        @endfor
                                    </div>

                                    <div class="card border-0 shadow-sm rounded-4 p-4 bg-white mb-4 saas-currency-card">
                                        <div
                                            class="d-flex align-items-center justify-content-between border-bottom pb-3 mb-3">
                                            <div class="d-flex align-items-center gap-2">
                                                <div class="p-2 bg-secondary-subtle text-secondary rounded-3">
                                                    <i class="ti ti-world fs-5 d-block"></i>
                                                </div>
                                                <h5 class="fw-bold mb-0 text-dark saas-card-title">Other Currencies Pricing
                                                    & Wholesales</h5>
                                            </div>

                                            <div class="d-flex align-items-center gap-2">
                                                <input type="hidden" id="selectedDynamicCurrency" value="EUR">

                                                <div class="g2g-curr-select-container" id="g2gCurrencyDropdown">
                                                    <div class="g2g-curr-select-trigger">
                                                        <span id="g2g_curr_active_label">EUR (Euro)</span>
                                                        <i class="ti ti-chevron-down text-muted"
                                                            style="transition: transform 0.2s; font-size: 0.95rem;"></i>
                                                    </div>
                                                    <div class="g2g-curr-dropdown-menu">
                                                        <div class="g2g-curr-dropdown-item is-selected" data-val="EUR">EUR
                                                            (Euro)</div>
                                                        <div class="g2g-curr-dropdown-item" data-val="GBP">GBP (Pound)
                                                        </div>
                                                        <div class="g2g-curr-dropdown-item" data-val="SGD">SGD (Singapore)
                                                        </div>
                                                        <div class="g2g-curr-dropdown-item" data-val="MYR">MYR (Malaysia)
                                                        </div>
                                                        <div class="g2g-curr-dropdown-item" data-val="CAD">CAD (Canada)
                                                        </div>
                                                        <div class="g2g-curr-dropdown-item" data-val="AUD">AUD (Australia)
                                                        </div>
                                                    </div>
                                                </div>

                                                <button type="button" id="addCurrencyBtn"
                                                    class="btn-add-currency d-inline-flex align-items-center gap-1">
                                                    <i class="ti ti-plus"></i> Add Currency
                                                </button>
                                            </div>
                                        </div>

                                        <div id="dynamicCurrencyContainer">
                                            @php
                                                $existingPricing = old('other_pricing', $offer->other_pricing ?? []);
                                            @endphp

                                            @if (!empty($existingPricing))
                                                @foreach ($existingPricing as $index => $op)
                                                    <div class="row g-3 mb-3 align-items-end currency-row"
                                                        data-currency="{{ $op['currency'] }}">
                                                        <div class="col-md-3">
                                                            <label class="form-label saas-label">Currency</label>
                                                            <input type="text" name="other_currency[]"
                                                                class="form-control saas-input text-uppercase saas-input-readonly"
                                                                value="{{ $op['currency'] }}" readonly>
                                                        </div>
                                                        <div class="col-md-4">
                                                            <label class="form-label saas-label">Specific Unit
                                                                Price</label>
                                                            <input type="number" step="0.01" name="other_price[]"
                                                                class="form-control saas-input" placeholder="0.00"
                                                                value="{{ $op['unit_price'] ?? '' }}">
                                                        </div>
                                                        <div class="col-md-3">
                                                            <label class="form-label saas-label">Wholesale Sync Map</label>
                                                            <input type="text" name="other_wholesale_currency[]"
                                                                class="form-control saas-input text-uppercase saas-input-readonly"
                                                                value="{{ $op['currency'] }}" readonly>
                                                        </div>
                                                        <div class="col-md-2 text-end">
                                                            <button type="button" class="btn-remove-currency w-100"
                                                                onclick="removeCurrencyRow(this)">
                                                                <i class="ti ti-trash"></i> Remove
                                                            </button>
                                                        </div>
                                                    </div>
                                                @endforeach
                                            @endif
                                        </div>

                                        <div id="emptyCurrencyState"
                                            class="text-center py-4 text-muted {{ !empty($existingPricing) ? 'd-none' : '' }}">
                                            <i class="ti ti-coins d-block mb-2 fs-2 text-light"></i>
                                            <small class="fw-semibold">No additional currency matrices specified.
                                                Defaulting to main USD setup.</small>
                                        </div>

                                        <div class="p-3 mt-3 saas-note-box">
                                            <div class="d-flex gap-2">
                                                <i class="ti ti-info-circle text-danger mt-0.5"
                                                    style="font-size: 1.1rem;"></i>
                                                <div class="lh-sm">
                                                    <span class="d-block fw-bold text-dark small">G2G Currency
                                                        Specification Note:</span>
                                                    <p class="mb-0 text-muted small saas-note-text">
                                                        As per G2G OpenAPI protocols, configuring alternative currency
                                                        matrices (`other_pricing`) automatically links the respective
                                                        structural wholesale tiers (`wholesale_details`) for that target
                                                        currency code reference. Ensure values match real-time market
                                                        conversion thresholds to avoid API validation dropouts.
                                                    </p>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <div class="col-lg-4">
                                    <div class="card border-0 shadow-sm rounded-4 p-4 bg-white mb-4">
                                        <div class="d-flex align-items-center gap-2 mb-3 border-bottom pb-3">
                                            <div class="p-2 bg-warning-subtle text-warning rounded-3">
                                                <i class="ti ti-map-pin fs-5 d-block"></i>
                                            </div>
                                            <h5 class="fw-bold mb-0 text-dark saas-card-title">Sales Territories</h5>
                                        </div>

                                        <div class="mb-2">
                                            <label class="form-label saas-label required-asterisk">Scope Type</label>

                                            @php
                                                $currentType = old(
                                                    'sales_territory_type',
                                                    $offer->sales_territory_settings['settings_type'] ?? 'global',
                                                );
                                                $labels = [
                                                    'global' => 'Global (No Restrictions)',
                                                    'by_country' => 'Allow Selected Countries',
                                                    'exclusion' => 'Exclude Selected Countries',
                                                ];
                                            @endphp

                                            <input type="hidden" name="sales_territory_type" id="territory_type_input"
                                                value="{{ $currentType }}">

                                            <div class="g2g-select-container" id="g2gTerritorySelect">
                                                <div class="g2g-select-trigger">
                                                    <span
                                                        id="g2g_active_label">{{ $labels[$currentType] ?? 'Global (No Restrictions)' }}</span>
                                                    <i class="ti ti-chevron-down text-muted"
                                                        style="transition: transform 0.2s; font-size: 0.95rem;"></i>
                                                </div>
                                                <div class="g2g-dropdown-menu">
                                                    <div class="g2g-dropdown-item {{ $currentType == 'global' ? 'is-selected' : '' }}"
                                                        data-val="global">Global (No Restrictions)</div>
                                                    <div class="g2g-dropdown-item {{ $currentType == 'by_country' ? 'is-selected' : '' }}"
                                                        data-val="by_country">Allow Selected Countries</div>
                                                    <div class="g2g-dropdown-item {{ $currentType == 'exclusion' ? 'is-selected' : '' }}"
                                                        data-val="exclusion">Exclude Selected Countries</div>
                                                </div>
                                            </div>
                                        </div>

                                        <div class="g2g-country-wrapper {{ $currentType !== 'global' ? 'is-visible' : '' }}"
                                            id="g2gCountryBox">
                                            <label class="form-label saas-label">Countries (ISO Alpha-2)</label>
                                            @php
                                                $currentCountries = $offer->sales_territory_settings['countries'] ?? [];
                                                $countriesString = is_array($currentCountries)
                                                    ? implode(',', $currentCountries)
                                                    : '';
                                            @endphp
                                            <input type="text" name="countries"
                                                class="form-control saas-input text-lowercase g2g-country-input"
                                                value="{{ old('countries', $countriesString) }}"
                                                placeholder="us,my,sg,cn">
                                        </div>
                                    </div>

                                    <div class="card border-0 shadow-sm p-4 bg-white position-sticky saas-hub-box">
                                        <div class="d-flex align-items-center gap-2 mb-4 border-bottom pb-3">
                                            <div class="p-2 bg-dark-subtle text-dark rounded-3 saas-hub-header-icon">
                                                <i class="ti ti-refresh fs-5 d-block"></i>
                                            </div>
                                            <h5 class="fw-bold mb-0 text-dark saas-card-title">Integration Hub</h5>
                                        </div>

                                        <div class="mb-3">
                                            <span class="saas-label d-block mb-2">G2G Live Offer Identifier</span>
                                            <div class="d-flex align-items-center justify-content-between saas-live-badge">
                                                <span class="fw-semibold text-secondary saas-live-badge-title">Offer Code
                                                    Reference</span>
                                                @if (!empty($offer->offer_id))
                                                    <span
                                                        class="badge px-2.5 py-1.5 rounded-2 font-monospace fw-bold saas-live-badge-value">
                                                        {{ $offer->offer_id }}
                                                    </span>
                                                @else
                                                    <span
                                                        class="badge px-2.5 py-1.5 rounded-2 fw-bold saas-live-badge-fallback">
                                                        Dynamic Auto-Link
                                                    </span>
                                                @endif
                                            </div>
                                        </div>

                                        <div class="mb-4">
                                            <span class="saas-label d-block mb-2">Target Connection</span>
                                            <div class="card shadow-none saas-connect-card">
                                                <div class="saas-connect-header">
                                                    <div class="d-flex align-items-start gap-3">
                                                        <div class="g2g-square-icon g2g-icon-primary">
                                                            <i class="ti ti-box" style="font-size: 18px;"></i>
                                                        </div>
                                                        <div class="w-100">
                                                            <small
                                                                class="d-block fw-bold text-uppercase saas-connect-title-lbl">Product
                                                                Marketplace Map</small>
                                                            <h6 class="g2g-main-title style-title saas-connect-title-txt"
                                                                style="margin: 2px 0 6px 0;">
                                                                {{ $offer->product->product_name ?? 'Gift Cards > Apple > SE' }}
                                                            </h6>

                                                            <div class="d-flex align-items-center mt-1">
                                                                <div class="saas-id-pill">
                                                                    <span class="text-muted font-monospace me-1"
                                                                        style="font-weight: 500;">ID:</span>
                                                                    <span class="font-monospace fw-semibold text-primary"
                                                                        style="letter-spacing: -0.2px;">
                                                                        {{ $offer->product_id ? substr($offer->product_id, 0, 8) . '...' : 'f27c4bb9...' }}
                                                                    </span>
                                                                </div>
                                                                <button type="button"
                                                                    class="g2g-interactive-copy d-inline-flex align-items-center"
                                                                    onclick="navigator.clipboard.writeText('{{ $offer->product_id ?? '' }}'); let icon = this.querySelector('i'); icon.className = 'ti ti-check text-success'; setTimeout(() => { icon.className = 'ti ti-copy'; }, 1500);"
                                                                    title="Copy Product ID">
                                                                    <i class="ti ti-copy" style="font-size: 13px;"></i>
                                                                </button>
                                                            </div>
                                                        </div>
                                                    </div>
                                                </div>
                                                <div class="saas-connect-footer">
                                                    <div class="row g-0 align-items-center">
                                                        <div class="col-6 pe-2 g2g-grid-divider">
                                                            <small
                                                                class="d-block fw-bold text-uppercase g2g-footer-grid-lbl">Brand
                                                                / Publisher</small>
                                                            <span
                                                                class="fw-bold text-dark d-block mt-0.5 g2g-footer-grid-val">
                                                                {{ $offer->brand->brand_name ?? 'Apple' }}
                                                            </span>
                                                        </div>
                                                        <div class="col-6 ps-3">
                                                            <small
                                                                class="d-block fw-bold text-uppercase g2g-footer-grid-lbl">Service
                                                                Group</small>
                                                            <span
                                                                class="fw-bold text-info d-block mt-0.5 g2g-footer-grid-val">
                                                                {{ $offer->service->service_name ?? 'Gift Cards' }}
                                                            </span>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>

                                        <div class="mb-3">
                                            <button type="button" id="fetchAttributesBtn" class="btn w-100 btn-outline-primary"
                                                data-url="{{ route('admin.g2g.offers.fetch-attributes', $offer->id) }}"
                                                data-force="{{ $offer->offer_attributes ? 'true' : 'false' }}"
                                                title="Fetch missing attributes from G2G (saves locally, does not push)">
                                                <i class="ti ti-download me-2"></i> Fetch Attributes from G2G
                                            </button>
                                        </div>

                                        <button type="submit" data-loading class="btn w-100 g2g-cyber-btn mt-1">
                                            <span class="btn-text d-flex align-items-center justify-content-center gap-2">
                                                <i class="ti ti-bolt" style="font-size: 1rem;"></i> Push Live to G2G
                                                Market
                                            </span>
                                            <span
                                                class="btn-spinner d-none align-items-center justify-content-center gap-2">
                                                <span class="spinner-border" role="status" aria-hidden="true"></span>
                                                <span style="color: #eef2f4; font-weight: 700;">Transmitting Data...</span>
                                            </span>
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>
            </form>
        </div>
    </div>
@endsection

@push('scripts')
    <script src="{{ asset('js/edit-offer.js') }}"></script>
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const btn = document.getElementById('fetchAttributesBtn');
            if (!btn) return;

            btn.addEventListener('click', function () {
                const url = btn.dataset.url;
                const force = btn.dataset.force === 'true';
                const originalText = btn.innerHTML;

                btn.disabled = true;
                btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span> Fetching...';

                const formData = new FormData();
                if (force) {
                    formData.append('force', 'true');
                }

                fetch(url, {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                        'Accept': 'application/json',
                    },
                    body: formData,
                })
                .then(response => response.json())
                .then(data => {
                    if (data.status) {
                        // Update hidden field with new attributes
                        const hiddenField = document.querySelector('input[name="offer_attributes_json"]');
                        if (hiddenField) {
                            hiddenField.value = JSON.stringify(data.attributes);
                        }
                        // Update force flag for subsequent clicks
                        btn.dataset.force = 'true';
                        // Show success toast/message
                        if (window.toastr) {
                            toastr.success(data.message || 'Attributes fetched. Not yet pushed to G2G.');
                        } else {
                            alert(data.message || 'Attributes fetched. Not yet pushed to G2G.');
                        }
                    } else {
                        // Show error toast/message
                        if (window.toastr) {
                            toastr.error(data.message || 'Failed to fetch attributes.');
                        } else {
                            alert(data.message || 'Failed to fetch attributes.');
                        }
                    }
                })
                .catch(err => {
                    console.error('Fetch attributes error:', err);
                    if (window.toastr) {
                        toastr.error('Network error while fetching attributes.');
                    } else {
                        alert('Network error while fetching attributes.');
                    }
                })
                .finally(() => {
                    btn.disabled = false;
                    btn.innerHTML = originalText;
                });
            });
        });
    </script>
@endpush
