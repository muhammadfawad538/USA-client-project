@extends('layouts.admin')
@section('title', 'All Products')
@section('content')
    <style>
        .dev-sync-card-wrapper.success .dev-card-main-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            width: 100%;
        }

        .dev-price-matrix-badge {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            padding: 4px 10px;
            border-radius: 6px;
            gap: 10px;
        }

        .matrix-item {
            display: flex;
            flex-direction: column;
            line-height: 1.2;
        }

        .matrix-label {
            font-size: 8px;
            font-weight: 700;
            color: #94a3b8;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .matrix-value {
            font-size: 11px;
        }

        .matrix-divider {
            color: #cbd5e1;
            font-size: 10px;
            user-select: none;
        }

        .text-success {
            color: #10b981 !important;
        }

        .text-primary {
            color: #0d6efd !important;
        }

        .price-card-wrapper {
            display: flex;
            flex-direction: column;
            gap: 3px;
            padding: 6px 10px;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            min-width: 170px;
        }

        .price-item {
            display: flex;
            justify-content: space-between;
            align-items: center;
            font-size: 12px;
        }

        .price-item .price-label {
            color: #64748b;
            font-weight: 500;
        }

        .price-item .price-val {
            color: #1e293b;
            font-weight: 600;
        }

        .profit-badge {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            background: #ecfdf5;
            color: #059669;
            border: 1px solid #a7f3d0;
            padding: 2px 8px;
            border-radius: 6px;
            font-size: 11px;
            font-weight: 600;
            margin: 3px 0;
        }

        .final-g2g-row {
            border-top: 1px dashed #cbd5e1;
            padding-top: 4px;
            margin-top: 2px;
        }

        .final-g2g-row .price-label {
            color: #2563eb;
            font-weight: 700;
        }

        .final-g2g-row .price-val {
            color: #2563eb;
            font-weight: 800;
            font-size: 13px;
        }
    </style>
    <link rel="stylesheet" href="{{ asset('css/product-edit.css') }}">
    <div class="main-card">
        @include('admin.partials.page-header', [
            'icon' => 'bi bi-bag',
            'title' => 'All Products',
            'subtitle' => 'All products across every connected supplier',
        
            'show_import' => true,
            'import_id' => 'btnImportProducts',
        
            {{-- Sync moved to the Listings module on 25 Aug. One sync operation, on the
                 screen that decides what is on sale, rather than two that can disagree. --}}
        
            'show_refresh' => true,
        ])

        @include('admin.partials.advanced-filter', [
            'filters' => [
                [
                    'col' => 'col-md-2',
                    'text_id' => 'brand-filter-text',
                    'menu_id' => 'brandFilter',
                    'placeholder' => 'Select Brand',
                    'search' => true,
                    'options' => \App\Helpers\Helper::brands(),
                ],
                [
                    'col' => 'col-md-2',
                    'text_id' => 'supplier-filter-text',
                    'menu_id' => 'supplierFilter',
                    'placeholder' => 'Select Supplier',
                    'search' => true,
                    // Built from the suppliers that actually have stock rather than a
                    // fixed list, so a connector added later needs no change here.
                    'options' => \App\Models\SupplierProductOffer::query()
                        ->select('supplier_key')
                        ->distinct()
                        ->orderBy('supplier_key')
                        ->pluck('supplier_key')
                        ->map(fn ($k) => ['label' => ucfirst($k), 'value' => $k])
                        ->all(),
                ],
                [
                    'col' => 'col-md-2',
                    'text_id' => 'category-filter-text',
                    'menu_id' => 'categoryFilter',
                    'placeholder' => 'Select Category',
                    'search' => true,
                    // The seven from the brand portfolio, read from the same place the
                    // sync rules are, so the list cannot drift from what is enforced.
                    'options' => collect(\App\Services\Catalog\StoreCategory::all())
                        ->map(fn ($c, $key) => ['label' => $c['label'], 'value' => $key])
                        ->values()
                        ->all(),
                ],
                [
                    'col' => 'col-md-2',
                    'text_id' => 'media-filter-text',
                    'menu_id' => 'mediaFilter',
                    'placeholder' => 'Images & copy',
                    /*
                     * 'search' => true, not false: the plain Bootstrap dropdown branch
                     * this partial renders for `search: false` has no data-menu-id, so
                     * vsGetValue('mediaFilter') below (used to build the ajax request)
                     * never finds a value, and nothing here ever triggered a reload on
                     * selection — the same generic wiring that reloads on selection only
                     * ever bound to #statusFilterMenu/#typeFilterMenu specifically, not
                     * this menu. The .vs-dropdown branch (used by brandFilter,
                     * categoryFilter etc. below) already does both correctly, including
                     * for a short static list like this one with no real search need.
                     */
                    'search' => true,
                    'options' => [
                        ['label' => 'Ready to show', 'value' => 'ready'],
                        ['label' => 'Needs more assets', 'value' => 'partial'],
                        ['label' => 'No assets', 'value' => 'missing'],
                        ['label' => 'Low-resolution cover', 'value' => 'low_resolution'],
                    ],
                ],
                [
                    'col' => 'col-md-2',
                    'text_id' => 'added-filter-text',
                    'menu_id' => 'addedFilter',
                    'placeholder' => 'Recently added',
                    'search' => false,
                    'options' => [
                        ['label' => 'Added in the last 7 days', 'value' => 'recent'],
                    ],
                ],
                [
                    'col' => 'col-md-2',
                    'text_id' => 'region-filter-text',
                    'menu_id' => 'regionFilter',
                    'placeholder' => 'Select Region',
                    'search' => true,
                    // Built from the regions the catalogue actually holds rather than a
                    // fixed country list, so it never offers a region with no stock.
                    'options' => \App\Models\Product::query()
                        ->whereNotNull('region_code')
                        ->select('region_code')
                        ->distinct()
                        ->orderBy('region_code')
                        ->pluck('region_code')
                        ->map(fn ($code) => ['label' => strtoupper($code), 'value' => $code])
                        ->all(),
                ],
                [
                    'col' => 'col-md-2',
                    'text_id' => 'storefront-filter-text',
                    'menu_id' => 'storefrontFilter',
                    'placeholder' => 'Storefront',
                    'search' => false,
                    // Storefront reach only. The marketplaces carry everything.
                    'options' => [
                        ['label' => 'Shown to everyone', 'value' => \App\Services\Catalog\StoreCategory::VISIBLE_GLOBALLY],
                        ['label' => 'Shown in its region', 'value' => \App\Services\Catalog\StoreCategory::VISIBLE_IN_REGION],
                        ['label' => 'Not on storefront', 'value' => \App\Services\Catalog\StoreCategory::HIDDEN],
                    ],
                ],
                [
                    'col' => 'col-md-2',
                    'text_id' => 'status-filter-text',
                    'menu_id' => 'statusFilterMenu',
                    'placeholder' => 'Select Status',
                    'search' => true,
                    'options' => [
                        ['label' => 'Available', 'value' => '1'],
                        ['label' => 'Unavailable', 'value' => '0'],
                    ],
                ],
                [
                    'col' => 'col-md-2',
                    'text_id' => 'sync-filter-text',
                    'menu_id' => 'syncFilterMenu',
                    'placeholder' => 'Select Sync Status',
                    'search' => true,
                    'options' => [
                        ['label' => 'Synced', 'value' => '1'],
                        ['label' => 'Not Synced', 'value' => '0'],
                    ],
                ],
            ],
        ])

        <div class="table-responsive-custom">
            <table id="productTable" class="table modern-lead-table align-middle">
                <thead>
                    <tr>
                        <th width="40" class="text-center no-sort">
                            <div class="modern-chk-container">
                                <input type="checkbox" id="selectAllRows" class="modern-table-chk">
                                <label for="selectAllRows"></label>
                            </div>
                        </th>
                        <th>#</th>
                        <th>Name</th>
                        <th>Brand</th>
                        <th>Category</th>
                        <th>Images & copy</th>
                        <th>Supplier</th>
                        <th>COST & PRICING</th>
                        <th>Stock Status</th>
                        <th>Status</th>
                        <th>Created At</th>
                        <th width="120">Action</th>
                    </tr>
                </thead>
                <tbody></tbody>
            </table>
        </div>
    </div>

    @include('admin.partials.bulk-sync-modal')
    @include('admin.partials.live-pricing-modal')
@endsection

@push('scripts')
    @vite(['resources/js/admin-product-sync.js'])
    <script>
        let liveProductPricingBaseUrl = "{{ url('admin/products') }}";
        let liveProductPricingUrl = "";
        let isUse = false;
    </script>
    <script src="{{ asset('js/live-product-pricing.js') }}"></script>

    <script>
        document.addEventListener('DOMContentLoaded', function() {
            document.addEventListener('click', function(e) {
                const targetBtn = e.target.closest('.btn-check-live-pricing');
                if (targetBtn) {
                    const productId = targetBtn.getAttribute('data-id');

                    let urlTemplate = window.ProductSyncConfig.livePricingUrl;
                    liveProductPricingUrl = urlTemplate.replace(':id', productId);

                    if (typeof window.initiateLivePricingFetch === 'function') {
                        window.initiateLivePricingFetch();
                    }
                }
            });
        });

        window.ProductSyncConfig = {
            csrfToken: "{{ csrf_token() }}",
            bulkSyncUrl: "{{ route('admin.products.bulk_sync.g2g') }}",
            syncG2gUrl: "{{ route('admin.products.sync.g2g', ':id') }}",
            deleteUrl: "{{ route('admin.products.delete', ':id') }}",
            importUrl: "{{ route('admin.products.import') }}",
            stopUrl: "{{ route('admin.products.import.stop') }}",
            livePricingUrl: "{{ route('admin.products.live.pricing', ':id') }}",
            isRunningInitially: {{ $isRunning ? 'true' : 'false' }}
        };

        $(document).ready(function() {
            window.productTable = initModernDataTable({
                tableId: '#productTable',
                checkbox: true,
                idField: 'id',
                ajax: {
                    url: "{{ route('admin.products.data') }}",
                    data: function(d) {
                        d.brand_id = vsGetValue('brandFilter') || "{{ request('brand') }}";
                        d.supplier = vsGetValue('supplierFilter');
                        d.store_category = vsGetValue('categoryFilter');
                        d.region = vsGetValue('regionFilter');
                        d.added = vsGetValue('addedFilter');
                        d.media = vsGetValue('mediaFilter');
                        d.storefront = vsGetValue('storefrontFilter');
                        d.status = vsGetValue('statusFilterMenu');
                        d.is_synced = vsGetValue('syncFilterMenu');
                    }
                },
                columns: [{
                        /*
                         * Explicit, because the helper gives priority 1 to every
                         * column that is computed in PHP, and there are now enough of
                         * those to push the product's own name out of the table. A
                         * products screen that collapses the name is not a products
                         * screen.
                         */
                        data: 'name',
                        responsivePriority: 1
                    },
                    {
                        data: 'brand',
                        name: 'brand_slug',
                        responsivePriority: 6
                    },
                    {
                        data: 'category'
                    },
                    {
                        // Added with the "Images & copy" heading. It was in the header
                        // and in the controller but not here, so DataTables was one
                        // column short of the table and threw before rendering a row.
                        data: 'media',
                        name: 'media_status',
                        orderable: false,
                        searchable: false,
                        // Below the trading columns. Useful, not vital.
                        responsivePriority: 7
                    },
                    {
                        data: 'suppliers',
                        name: 'suppliers',
                        orderable: false,
                        searchable: false
                    },
                    {
                        responsivePriority: 3,
                        data: 'supplier_price',
                        orderable: false,
                        searchable: false
                    },
                    {
                        responsivePriority: 5,
                        data: 'is_stocked',
                        searchable: false
                    },
                    {
                        responsivePriority: 4,
                        data: 'status_badge',
                        orderable: false,
                        searchable: false
                    },
                    {
                        data: 'created_at'
                    },
                    {
                        data: 'action',
                        orderable: false,
                        searchable: false,
                        className: 'text-center'
                    }
                ]
            });
        });
    </script>
@endpush
