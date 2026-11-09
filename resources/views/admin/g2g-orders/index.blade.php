@extends('layouts.admin')
@section('title', 'Marketplace Orders | DigVault')
@section('content')
    <div class="main-card">
        @include('admin.partials.page-header', [
            'icon' => 'bi bi-receipt',
            'title' => 'Marketplace Orders',
            'subtitle' => 'Customer orders across every connected marketplace',
        ])

        @include('admin.partials.advanced-filter', [
            'filters' => [
                [
                    'col' => 'col-md-3',
                    'text_id' => 'status-filter-text',
                    'menu_id' => 'statusFilter',
                    'placeholder' => 'Filter by Status',
                    'search' => false,
                    'options' => [
                        ['label' => 'Delivering', 'value' => 'delivering'],
                        ['label' => 'Completed', 'value' => 'completed'],
                        ['label' => 'Pending', 'value' => 'pending'],
                    ],
                ],
                [
                    'col' => 'col-md-3',
                    'text_id' => 'fulfillment-filter-text',
                    'menu_id' => 'fulfillmentFilter',
                    'placeholder' => 'Filter by Fulfilment',
                    'search' => false,
                    'options' => [
                        ['label' => 'Needs attention', 'value' => 'attention'],
                        ['label' => 'Held', 'value' => 'held'],
                        ['label' => 'Needs reconciling', 'value' => 'unknown'],
                        ['label' => 'Purchased', 'value' => 'purchased'],
                    ],
                ],
            ],
        ])

        <div class="table-responsive-custom">
            <table id="ordersTable" class="table modern-lead-table align-middle">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Order ID</th>
                        <th>Product</th>
                        <th>Marketplace</th>
                        <th>Store Name</th>
                        <th>Buyer ID</th>
                        <th>Marketplace status</th>
                        <th>Qty (Purchased/Delivered)</th>
                        <th>Financials</th>
                        <th>What to do</th>
                        <th>Created At</th>
                        <th width="100">Action</th>
                    </tr>
                </thead>
                <tbody></tbody>
            </table>
        </div>
    </div>
@endsection

@push('scripts')
    @vite(['resources/js/admin-order-sync.js'])
    <script>
        window.OfferSyncConfig = {
            importUrl: "{{ route('admin.g2g.orders.import') }}",
            stopUrl: "{{ route('admin.g2g.offers.import.stop') }}",
            isRunningInitially: {{ $isRunning ? 'true' : 'false' }}
        };

        $(document).ready(function() {
            window.ordersTable = initModernDataTable({
                tableId: '#ordersTable',
                ajax: {
                    url: "{{ route('admin.g2g.orders.data') }}",
                    data: function(d) {
                        d.status = vsGetValue('statusFilter');
                        d.fulfillment = vsGetValue('fulfillmentFilter');
                    }
                },
                columns: [{
                        data: 'order_id',
                        name: 'order_id',
                        className: 'font-monospace fw-bold text-dark'
                    },
                    {
                        data: 'product',
                        name: 'product_id',
                        orderable: false
                    },
                    {
                        data: 'marketplace',
                        name: 'marketplace'
                    },
                    {
                        // Rarely needed, so hidden to keep the list readable. Still
                        // searchable, and shown on the order's own page.
                        data: 'seller_store_name',
                        name: 'seller_store_name',
                        visible: false
                    },
                    {
                        data: 'buyer_id',
                        name: 'buyer_id',
                        className: 'font-monospace',
                        visible: false
                    },
                    {
                        data: 'order_status',
                        name: 'order_status'
                    },
                    {
                        data: 'quantities',
                        name: 'purchased_qty'
                    },
                    {
                        data: 'financials',
                        name: 'amount'
                    },
                    {
                        data: 'fulfillment',
                        name: 'fulfillment_status'
                    },
                    {
                        data: 'created_at'
                    },
                    {
                        data: 'action',
                        name: 'action',
                        orderable: false,
                        searchable: false,
                        className: 'text-center',
                    }
                ]
            });

            $('#statusFilter, #fulfillmentFilter').on('change', function() {
                if (window.ordersTable) window.ordersTable.draw();
            });

            // Retry, for orders that were never bought. Safe by construction: a held
            // order carries no fulfilment claim.
            $(document).on('click', '.retry-order', function() {
                const button = $(this);
                const id = button.data('id');

                button.prop('disabled', true);

                $.post("{{ url(config('admin.prefix').'/g2g-orders') }}/" + id + "/retry", {
                    _token: "{{ csrf_token() }}"
                }).done(function(res) {
                    showSuccess('Purchased', res.message);
                    window.ordersTable.draw(false);
                }).fail(function(xhr) {
                    showError('Not purchased', xhr.responseJSON?.message || 'The retry did not go through.');
                }).always(function() {
                    button.prop('disabled', false);
                });
            });

            // Reconcile, for orders a supplier went quiet on. Deliberately asks which
            // of two things happened rather than guessing: one answer closes the
            // order, the other releases it to be bought again.
            $(document).on('click', '.reconcile-order', function() {
                const id = $(this).data('id');
                const supplier = $(this).data('supplier') || '';

                Swal.fire({
                    title: 'Did the supplier charge for this order?',
                    html: `
                        <p class="text-muted" style="font-size:0.85rem;">
                            Check the ${supplier || 'supplier'} account before answering.
                            Releasing an order that was in fact charged means paying twice.
                        </p>
                        <p class="text-muted" style="font-size:0.8rem;">
                            If they charged you: enter their reference (the transaction id, not the marketplace order id)
                            and the code. For G2G the code is then sent to the buyer. If you do not have a code,
                            leave it empty and use Push code on the order page.
                        </p>
                        <input id="rec-ref" class="swal2-input" placeholder="Supplier order reference">
                        <textarea id="rec-codes" class="swal2-textarea" placeholder="Delivered codes, one per line"></textarea>
                    `,
                    showDenyButton: true,
                    showCancelButton: true,
                    confirmButtonText: 'Yes, charged - record it',
                    denyButtonText: 'No charge found - release it',
                    confirmButtonColor: '#10b981',
                    denyButtonColor: '#f59e0b',
                }).then(function(result) {
                    if (result.isDismissed) return;

                    const url = "{{ url(config('admin.prefix').'/g2g-orders') }}/" + id + "/reconcile";

                    const payload = result.isConfirmed ? {
                        _token: "{{ csrf_token() }}",
                        outcome: 'charged',
                        supplier_key: supplier,
                        supplier_reference: $('#rec-ref').val(),
                        codes: $('#rec-codes').val(),
                    } : {
                        _token: "{{ csrf_token() }}",
                        outcome: 'not_charged',
                        reason: 'No matching charge found at the supplier.',
                    };

                    $.post(url, payload).done(function(res) {
                        showSuccess('Reconciled', res.message);
                        window.ordersTable.draw(false);
                    }).fail(function(xhr) {
                        showError('Not reconciled', xhr.responseJSON?.message || 'Could not reconcile this order.');
                    });
                });
            });
        });
    </script>
@endpush
