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
            ],
        ])

        <div class="table-responsive-custom">
            <table id="offerTable" class="table modern-lead-table align-middle">
                <thead>
                    <tr>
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
            isRunningInitially: {{ $isRunning ? 'true' : 'false' }}
        };

        $(document).ready(function() {
            window.offerTable = initModernDataTable({
                tableId: '#offerTable',
                ajax: {
                    url: "{{ route('admin.g2g.offers.data') }}",
                    data: function(d) {
                        d.brand_id = vsGetValue('brandFilter') || "{{ request('brand') }}";
                        d.status = vsGetValue('statusFilterMenu');
                        d.service_id = vsGetValue('serviceFilter');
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
