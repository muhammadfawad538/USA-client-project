@extends('layouts.admin')
@section('title', 'View Offer')
@section('content')

    <style>
        .fw-black {
            font-weight: 900;
        }

        .tracking-tight {
            letter-spacing: -0.03em;
        }

        .tracking-wider {
            letter-spacing: 0.05em;
        }

        .style-fs-14 {
            font-size: 14px;
        }

        .style-fs-13 {
            font-size: 13px;
        }

        .style-fs-11 {
            font-size: 11px;
        }
    </style>
    <div class="main-card">
        @include('admin.partials.page-header', [
            'icon' => 'bi bi-tags',
            'title' => 'View G2G Offer',
            'subtitle' => 'Synchronized Offer database registry',
            'show_back' => true,
            'back_url' => route('admin.g2g.offers.index'),
        ])
    </div>

    <div class="ultimate-workspace p-4 p-md-5 border border-light-subtle shadow-sm mt-3 bg-white rounded">
        <div class="card-body p-0">
            <div class="row g-5">

                <div class="col-lg-7 border-end border-light-subtle pe-lg-4">
                    <div class="mb-5">
                        <div class="saas-label text-uppercase text-muted fw-bold small mb-1">Offer Title / Identifier</div>
                        <h1 class="fw-bold text-dark mb-4" style="font-size: 30px; letter-spacing: -0.02em;">
                            {{ $offer->offer_title ?? 'Untitled Offer' }}
                        </h1>

                        <div class="d-flex flex-wrap gap-2">
                            <div
                                class="modern-pill bg-light px-3 py-1 rounded-pill d-inline-flex align-items-center border">
                                <span
                                    class="dot-glow me-2 {{ strtolower($offer->status) === 'live' || strtolower($offer->status) === 'active' ? 'bg-success' : 'bg-danger' }}"
                                    style="width: 8px; height: 8px; display: inline-block; border-radius: 50%; box-shadow: 0 0 8px currentColor;"></span>
                                <span class="small fw-semibold text-secondary">Status: {{ ucfirst($offer->status) }}</span>
                            </div>

                            <div
                                class="modern-pill bg-light px-3 py-1 rounded-pill d-inline-flex align-items-center border">
                                <i class="bi bi-lightning-charge text-muted me-2"></i>
                                <span class="small fw-semibold text-secondary">Speed:
                                    {{ ucfirst($offer->delivery_speed ?? 'Instant') }}</span>
                            </div>

                            <div
                                class="modern-pill bg-light px-3 py-1 rounded-pill d-inline-flex align-items-center border">
                                <i class="bi bi-hash text-muted me-1"></i>
                                <span class="small fw-semibold text-secondary">ID: {{ $offer->offer_id }}</span>
                            </div>

                            <div
                                class="modern-pill bg-light px-3 py-1 rounded-pill d-inline-flex align-items-center border">
                                <i class="bi bi-globe text-muted me-2"></i>
                                <span class="small fw-semibold text-secondary">Type:
                                    {{ ucfirst($offer->offer_type ?? 'Public') }}</span>
                            </div>
                        </div>
                    </div>

                    @if (!empty($offer->description))
                        <div class="mb-5 pt-4 border-top border-light-subtle">
                            <div class="saas-label text-uppercase text-muted fw-bold small mb-2">Description</div>
                            <div class="p-3 bg-light rounded text-secondary fs-6" style="white-space: pre-line;">
                                {!! $offer->description !!}
                            </div>
                        </div>
                    @endif

                    <div class="row g-4 pt-4 border-top border-light-subtle">
                        <div class="col-sm-4">
                            <div class="saas-label text-uppercase text-muted fw-bold small mb-1">Seller ID</div>
                            <div class="fw-semibold text-dark fs-6">
                                <i class="bi bi-person text-muted me-1"></i> {{ $offer->seller_id }}
                            </div>
                        </div>

                        <div class="col-sm-4">
                            <div class="saas-label text-uppercase text-muted fw-bold small mb-1">Product & Brand</div>
                            <div class="fw-semibold text-dark fs-6">
                                <i class="bi bi-box-seam text-muted me-1"></i>
                                {{ $offer->product->product_name ?? 'Prod #' . Str::limit($offer->product_id, 8) }}
                                <div class="text-muted small mt-1">(Brand:
                                    {{ $offer->brand->brand_name ?? '#' . Str::limit($offer->brand_id, 8) }})</div>
                            </div>
                        </div>

                        <div class="col-sm-4">
                            <div class="saas-label text-uppercase text-muted fw-bold small mb-1">Region & Service</div>
                            <div class="fw-semibold text-dark fs-6">
                                <i class="bi bi-geo-alt text-muted me-1"></i>
                                {{ $offer->product->region_name ?? 'Reg: #' . Str::limit($offer->region_id, 8) }}
                                <div class="text-muted small mt-1">(Srv:
                                    {{ $offer->service->service_name ?? '#' . Str::limit($offer->service_id, 8) }})</div>
                            </div>
                        </div>
                    </div>

                    <div class="row g-4 pt-4 mt-2 border-top border-light-subtle">
                        @if (!empty($offer->offer_attributes))
                            <div class="col-sm-6">
                                <div class="saas-label text-uppercase text-muted fw-bold small mb-2">Offer Attributes</div>
                                <div class="bg-light p-3 rounded shadow-sm">
                                    <div class="table-responsive">
                                    <table class="table table-sm table-borderless mb-0 style-fs-14 text-secondary">
                                        <tbody>
                                            @foreach ($offer->offer_attributes as $attr)
                                                @if (is_array($attr) && isset($attr['attribute_value']))
                                                    <tr>
                                                        <td class="fw-bold ps-0 text-dark text-nowrap" style="width: 1%;">Attribute:
                                                        </td>
                                                        <td class="text-wrap text-break">{{ $attr['attribute_value'] }}
                                                        </td>
                                                    </tr>
                                                @elseif(is_string($attr) && is_array(json_decode($attr, true)))
                                                    @php $jsonAttr = json_decode($attr, true); @endphp
                                                    <tr>
                                                        <td class="fw-bold ps-0 text-dark">Attribute:</td>
                                                        <td class="text-wrap text-break">
                                                            {{ $jsonAttr['attribute_value'] ?? 'N/A' }}</td>
                                                    </tr>
                                                @else
                                                    <tr>
                                                        <td class="fw-bold ps-0 text-dark">Value:</td>
                                                        <td class="text-wrap text-break">
                                                            {{ is_array($attr) ? json_encode($attr) : $attr }}</td>
                                                    </tr>
                                                @endif
                                            @endforeach
                                        </tbody>
                                    </table>
                                    </div>
                                </div>
                            </div>
                        @endif

                        @if (!empty($offer->code_label) || !empty($offer->delivery_type))
                            <div class="col-sm-6">
                                <div class="saas-label text-uppercase text-muted fw-bold small mb-2">Delivery &
                                    Configuration</div>
                                <div class="bg-light p-3 rounded h-100 shadow-sm">
                                    @if (!empty($offer->code_label))
                                        <div class="mb-3">
                                            <span class="small d-block text-muted mb-1">Code Labels:</span>
                                            @foreach (explode(',', $offer->code_label) as $label)
                                                <span
                                                    class="badge bg-info-subtle text-info border border-info-subtle me-1 px-2 py-1">{{ trim($label) }}</span>
                                            @endforeach
                                        </div>
                                    @endif

                                    @if (!empty($offer->delivery_type))
                                        <div>
                                            <span class="small d-block text-muted mb-1">Delivery Types:</span>
                                            @foreach ((array) $offer->delivery_type as $dtype)
                                                <span
                                                    class="badge bg-dark-subtle text-dark border border-secondary-subtle me-1 px-2 py-1">{{ ucfirst(str_replace('_', ' ', $dtype)) }}</span>
                                            @endforeach
                                        </div>
                                    @endif
                                </div>
                            </div>
                        @endif
                    </div>

                    @if (!empty($offer->wholesale_details) || !empty($offer->other_pricing) || !empty($offer->other_wholesale_details))
                        <div class="pt-4 mt-4 border-top border-light-subtle">
                            <h5 class="fw-bold text-dark mb-3" style="font-size: 16px;">Pricing Matrices & Wholesale tiers
                            </h5>

                            @if (!empty($offer->wholesale_details))
                                <div class="mb-4">
                                    <div class="saas-label text-uppercase text-muted fw-bold small mb-2">Standard Wholesale
                                        Pricing ({{ strtoupper($offer->currency) }})</div>
                                    <div class="table-responsive shadow-sm rounded">
                                        <table class="table table-bordered table-sm align-middle bg-light style-fs-14 mb-0">
                                            <thead class="table-light text-secondary">
                                                <tr>
                                                    <th class="ps-3">Min Qty</th>
                                                    <th>Max Qty</th>
                                                    <th>Unit Price</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @foreach ($offer->wholesale_details as $tier)
                                                    <tr>
                                                        <td class="ps-3">{{ $tier['min'] ?? '1' }} Units</td>
                                                        <td>{{ $tier['max'] ?? '∞' }} Units</td>
                                                        <td class="fw-bold text-primary">
                                                            {{ number_format($tier['unit_price'] ?? 0, 2) }}</td>
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            @endif

                            @if (!empty($offer->other_pricing))
                                <div class="mb-4">
                                    <div class="saas-label text-uppercase text-muted fw-bold small mb-2">Other Currencies
                                        Fixed Pricing</div>
                                    <div class="d-flex flex-wrap gap-2">
                                        @foreach ($offer->other_pricing as $oprice)
                                            <div
                                                class="px-3 py-2 bg-light border rounded d-flex align-items-center shadow-sm">
                                                <span
                                                    class="badge bg-secondary me-2">{{ $oprice['currency'] ?? 'USD' }}</span>
                                                <span
                                                    class="fw-bold text-dark">{{ number_format($oprice['unit_price'] ?? 0, 2) }}</span>
                                            </div>
                                        @endforeach
                                    </div>
                                </div>
                            @endif

                            @if (!empty($offer->other_wholesale_details))
                                <div>
                                    <div class="saas-label text-uppercase text-muted fw-bold small mb-2">International
                                        Wholesale Tiers</div>
                                    @foreach ($offer->other_wholesale_details as $owho)
                                        <div class="p-3 bg-light rounded border mb-2 shadow-sm">
                                            <div class="fw-bold text-secondary mb-2 small text-uppercase">Currency:
                                                {{ $owho['currency'] ?? 'Unknown' }}</div>
                                            <div class="table-responsive">
                                            <table class="table table-sm table-borderless mb-0 style-fs-13">
                                                <thead>
                                                    <tr class="border-bottom text-muted">
                                                        <th>Tier Min-Max</th>
                                                        <th class="text-end">Tier Price</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    @foreach ($owho['wholesale_details'] ?? [] as $w_detail)
                                                        <tr>
                                                            <td>{{ $w_detail['min'] }} - {{ $w_detail['max'] }} units</td>
                                                            <td class="text-end fw-bold text-success">
                                                                {{ number_format($w_detail['unit_price'], 2) }}</td>
                                                        </tr>
                                                    @endforeach
                                                </tbody>
                                            </table>
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    @endif
                </div>

                <div class="col-lg-5 ps-lg-4">
                    <div class="mb-5 bg-light-subtle border p-4 rounded shadow-sm">
                        <div class="saas-label text-uppercase text-muted fw-bold small mb-2">
                            <i class="bi bi-lightning border-0 p-0 text-primary me-1"></i> Commercial Asset Value
                        </div>
                        <div class="mt-2">
                            <div class="price-vault d-flex align-items-baseline">
                                <span
                                    class="vault-currency fs-4 fw-bold text-muted me-2">{{ strtoupper($offer->currency ?? 'USD') }}</span>
                                <span
                                    class="vault-amount display-5 fw-black text-primary tracking-tight">{{ number_format($offer->unit_price, 2) }}</span>
                            </div>
                        </div>
                    </div>

                    <div class="pt-4 border-top border-light-subtle mb-5">
                        <div class="saas-label text-uppercase text-muted fw-bold small mb-3">Stock & Quantity Status</div>

                        <div class="row g-4 bg-light p-3 rounded shadow-sm">
                            <div class="col-6">
                                <small class="text-muted d-block text-uppercase style-fs-11">Available Qty</small>
                                <span class="fs-4 fw-black text-dark">{{ number_format($offer->available_qty) }}</span>
                            </div>
                            <div class="col-6">
                                <small class="text-muted d-block text-uppercase style-fs-11">API Quantity</small>
                                <span class="fs-4 fw-bold text-secondary">{{ number_format($offer->api_qty) }}</span>
                            </div>
                            <div class="col-6 pt-2 border-top border-white">
                                <small class="text-muted d-block text-uppercase style-fs-11">Min Order Qty</small>
                                <span class="fs-5 fw-semibold text-dark">{{ number_format($offer->min_qty) }}</span>
                            </div>
                            <div class="col-6 pt-2 border-top border-white">
                                <small class="text-muted d-block text-uppercase style-fs-11">Low Stock Alert</small>
                                <span
                                    class="fs-5 fw-bold text-danger">{{ number_format($offer->low_stock_alert_qty) }}</span>
                            </div>
                        </div>
                    </div>

                    @if (!empty($offer->sales_territory_settings))
                        <div class="pt-4 border-top border-light-subtle mb-5">
                            <div class="saas-label text-uppercase text-muted fw-bold small mb-2">Sales Territory
                                Configuration</div>
                            <div class="p-3 border rounded bg-light shadow-sm">
                                <div class="small mb-1"><strong>Setting Type:</strong>
                                    {{ ucfirst($offer->sales_territory_settings['settings_type'] ?? 'Global') }}</div>
                                @if (!empty($offer->sales_territory_settings['countries']))
                                    <div class="small mt-2">
                                        <strong>Allowed Countries:</strong>
                                        <div class="d-flex flex-wrap gap-1 mt-1">
                                            @foreach ($offer->sales_territory_settings['countries'] as $country)
                                                <span
                                                    class="badge bg-secondary font-monospace">{{ strtoupper($country) }}</span>
                                            @endforeach
                                        </div>
                                    </div>
                                @else
                                    <span class="text-success small"><i class="bi bi-check-circle-fill"></i> Available
                                        Worldwide</span>
                                @endif
                            </div>
                        </div>
                    @endif

                    <div class="pt-4 border-top border-light-subtle">
                        <div class="saas-label text-uppercase text-muted fw-bold small mb-4">System Metrics Timeline</div>

                        <div class="metric-timeline position-relative ps-4 border-start border-light-subtle ms-2">

                            @if ($offer->api_created_at)
                                <div class="timeline-node mb-4 position-relative">
                                    <span class="position-absolute bg-secondary rounded-circle"
                                        style="width:10px; height:10px; left:-29px; top:5px;"></span>
                                    <div class="metric-title text-muted text-uppercase fw-bold tracking-wider"
                                        style="font-size:11px;">G2G API Record Established</div>
                                    <div class="metric-time fw-semibold text-dark fs-6">
                                        {{ \Carbon\Carbon::createFromTimestampMs($offer->api_created_at)->format('d M Y, h:i A') }}
                                    </div>
                                </div>
                            @endif

                            {{-- Local Database Ingestion Time --}}
                            <div class="timeline-node mb-4 position-relative">
                                <span class="position-absolute bg-primary rounded-circle"
                                    style="width:10px; height:10px; left:-29px; top:5px;"></span>
                                <div class="metric-title text-muted text-uppercase fw-bold tracking-wider"
                                    style="font-size:11px;">Record Ingested into Database</div>
                                <div class="metric-time fw-semibold text-dark fs-6">
                                    {{ \Carbon\Carbon::parse($offer->created_at)->format('d M Y, h:i A') }}
                                </div>
                            </div>

                            {{-- Last Refresh/Update Sync --}}
                            <div class="timeline-node position-relative">
                                <span class="position-absolute bg-success rounded-circle"
                                    style="width:12px; height:12px; left:-30px; top:4px; box-shadow: 0 0 8px #198754;"></span>
                                <div class="metric-title text-success text-uppercase fw-bold tracking-wider"
                                    style="font-size:11px;">Last Refresh Sync (Full Details)</div>
                                <div class="metric-time fw-bold text-success fs-5">
                                    {{ \Carbon\Carbon::parse($offer->updated_at)->format('d M Y, h:i A') }}
                                </div>
                                @if ($offer->api_updated_at)
                                    <small class="text-muted d-block mt-1">(G2G Origin Source Update:
                                        {{ \Carbon\Carbon::createFromTimestampMs($offer->api_updated_at)->format('d M Y, h:i A') }})</small>
                                @endif
                            </div>
                        </div>
                    </div>

                </div>
            </div>
        </div>
    </div>
@endsection
