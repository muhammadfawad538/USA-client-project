@extends('layouts.admin')
@section('title', 'Marketplace Offers | DigVault')
@section('content')
    <div class="main-card">
        @include('admin.partials.page-header', [
            'icon' => 'bi bi-tags',
            'title' => 'Marketplace Offers',
            'subtitle' => 'Live offers across every connected marketplace',
            'show_import' => true,
            'import_id' => 'btnImportProducts',
            'show_refresh' => true,
        ])

        @include('admin.partials.advanced-filter', [
            'filters' => [
                [
                    'col' => 'col-md-2',
                    'text_id' => 'service-filter-text',
                    'menu_id' => 'serviceFilter',
                    'placeholder' => 'Select Service',
                    'search' => true,
                    'options' => $services->map(function ($service) {
                            return [
                                'label' => $service->service_name . ' (' . $service->offers_count . ')',
                                'value' => $service->service_id,
                            ];
                        })->toArray(),
                ],
                [
                    'col' => 'col-md-2',
                    'text_id' => 'brand-filter-text',
                    'menu_id' => 'brandFilter',
                    'placeholder' => 'Select Brand',
                    'search' => true,
                    'options' => \App\Helpers\Helper::brands(),
                ],
                {{--
                    Client request: a distinguishable filter for every connected
                    marketplace (G2G, G2A, Gamivo). Offers only ever land in this
                    table's `marketplace` column once that marketplace's own sync
                    writes them here -- today that's G2G only, so G2A/Gamivo will
                    correctly show no rows until those syncs populate this table
                    too (see G2GOfferController::data()).
                --}}
                [
                    'col' => 'col-md-2',
                    'text_id' => 'marketplace-filter-text',
                    'menu_id' => 'marketplaceFilter',
                    'placeholder' => 'Select Marketplace',
                    'search' => true,
                    'options' => [
                        ['label' => 'G2G', 'value' => 'g2g'],
                        ['label' => 'G2A', 'value' => 'g2a'],
                        ['label' => 'Gamivo', 'value' => 'gamivo'],
                    ],
                ],
            ],
        ])

        <div id="bulkOfferBar" class="d-none align-items-center gap-2 flex-wrap mb-3 p-3 rounded"
            style="background:#f8f9fa;border:1px solid #e9ecef;">
            <span><strong><span id="bulkOfferCount">0</span></strong> selected</span>
            <button class="btn btn-sm btn-danger" id="bulkDeleteOffers">Delete selected</button>
        </div>

        <div class="table-responsive-custom">
            <table id="offerTable" class="table modern-lead-table align-middle">
                <thead>
                    <tr>
                        <th width="40" class="text-center no-sort">
                            <div class="modern-chk-container">
                                <input type="checkbox" id="selectAllRows" class="modern-table-chk">
                                <label for="selectAllRows"></label>
                            </div>
                        </th>
                        <th>#</th>
                        <th>Title </th>
                        <th>Stock </th>
                        <th>Currency </th>
                        <th>Unit Price</th>
                        <th>Sale</th>
                        <th width="120">Action</th>
                    </tr>
                </thead>
                <tbody></tbody>
            </table>
        </div>
    </div>
@endsection

@push('scripts')
    @vite(['resources/js/admin-offer-sync.js'])
    <script>
        window.OfferSyncConfig = {
            importUrl: "{{ route('admin.g2g.offers.import') }}",
            stopUrl: "{{ route('admin.g2g.offers.import.stop') }}",
            bulkDeleteUrl: "{{ route('admin.g2g.offers.bulk-delete') }}",
            isRunningInitially: {{ $isRunning ? 'true' : 'false' }}
        };

        $(document).ready(function() {
            window.offerTable = initModernDataTable({
                tableId: '#offerTable',
                checkbox: true,
                idField: 'id',
                ajax: {
                    url: "{{ route('admin.g2g.offers.data') }}",
                    data: function(d) {
                        d.brand_id = vsGetValue('brandFilter') || "{{ request('brand') }}";
                        d.status = vsGetValue('statusFilterMenu');
                        d.service_id = vsGetValue('serviceFilter');
                        d.marketplace = vsGetValue('marketplaceFilter');
                    }
                },
                columns: [{
                        data: 'offer_title',
                        name: 'offer_title'
                    },
                    {
                        data: 'available_qty',
                        name: 'available_qty'
                    },
                    {
                        data: 'currency',
                        name: 'currency'
                    },
                    {
                        data: 'unit_price',
                        name: 'unit_price'
                    },
                    {
                        data: 'sale',
                        name: 'sale'
                    },
                    {
                        data: 'action',
                        orderable: false,
                        searchable: false,
                        className: 'text-center',
                    }
                ]
            });
        });
    </script>
@endpush
