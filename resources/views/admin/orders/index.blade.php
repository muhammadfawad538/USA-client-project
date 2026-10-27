@extends('layouts.admin')
@section('title', 'Supplier Purchases | DigVault')
@section('content')
    <div class="main-card">
        @include('admin.partials.page-header', [
            'icon' => 'bi bi-receipt',
            'title' => 'Supplier Purchases',
            'subtitle' => 'Stock we have bought from suppliers to fulfil marketplace orders',
            'show_import' => true,
            'import_id' => 'btnImportOrders',
            'show_refresh' => true,
        ])

        @include('admin.partials.advanced-filter', [
            'filters' => [
                [
                    'col' => 'col-md-3',
                    'text_id' => 'order-status-text',
                    'menu_id' => 'orderStatusFilter',
                    'placeholder' => 'Order Status',
                    'search' => true,
                    'options' => [
                        ['label' => 'Finished', 'value' => 'finished'],
                        ['label' => 'Pending', 'value' => 'pending'],
                        ['label' => 'Cancelled', 'value' => 'cancelled'],
                    ],
                ],
            ],
        ])

        <div class="table-responsive-custom">
            <table id="orderTable" class="table modern-lead-table align-middle">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Trx ID</th>
                        <th>Supplier</th>
                        <th>Product</th>
                        <th>Reference Mapping</th>
                        <th>Type</th>
                        <th>Total Price</th>
                        <th>Currency</th>
                        <th>Order Status</th>
                        <th>Fulfils Order</th>
                        <th>Created At</th>
                        <th width="100" class="text-center">Action</th>
                    </tr>
                </thead>
                <tbody></tbody>
            </table>
        </div>
    </div>
@endsection

@push('scripts')
    @vite(['resources/js/relograde-order-sync.js'])
    <script>
        window.OfferSyncConfig = {
            importUrl: "{{ route('admin.orders.import') }}",
            stopUrl: "{{ route('admin.orders.import.stop') }}",
            isRunningInitially: {{ $isRunning ? 'true' : 'false' }}
        };

        $(document).ready(function() {
            window.orderTable = initModernDataTable({
                tableId: '#orderTable',
                ajax: {
                    url: "{{ route('admin.orders.data') }}",
                    data: function(d) {
                        d.order_status = vsGetValue('orderStatusFilter');
                    }
                },
                columns: [{
                        data: 'trx',
                        className: 'font-monospace fw-bold text-dark'
                    },
                    {
                        data: 'supplier',
                        orderable: false,
                        searchable: false
                    },
                    {
                        data: 'product',
                        orderable: false,
                        searchable: false
                    },
                    {
                        data: 'reference',
                        className: 'font-monospace'
                    },
                    {
                        data: 'type'
                    },
                    {
                        data: 'order_status_badge',
                        orderable: false,
                        searchable: false
                    },
                    {
                        data: 'price_amount'
                    },
                    {
                        data: 'price_currency'
                    },
                    {
                        data: 'fulfils_order',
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

            $('#orderStatusFilter').on('change', function() {
                if (window.orderTable) {
                    window.orderTable.getInstance().ajax.reload(null, false);
                }
            });
        });
    </script>
@endpush
