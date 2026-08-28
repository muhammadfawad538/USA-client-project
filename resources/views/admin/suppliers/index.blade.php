@extends('layouts.admin')
@section('title', 'Suppliers')
@section('content')
    <div class="main-card">
        @include('admin.partials.page-header', [
            'icon' => 'bi bi-person',
            'title' => 'Suppliers',
            'subtitle' => 'Manage supplier integrations',
            'show_refresh' => true,
            'add_url' => route('admin.suppliers.create'),
        ])

        @include('admin.partials.advanced-filter', [
            'filters' => [],
        ])

        <div class="table-responsive-custom">
            <table id="supplierTable" class="table modern-lead-table align-middle">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Name</th>
                        <th>API URL</th>
                        <th>Created At</th>
                        <th>Status</th>
                        <th width="150">Action</th>
                    </tr>
                </thead>
                <tbody></tbody>
            </table>
        </div>
    </div>
@endsection

@push('scripts')
    <script>
        $(document).ready(function() {
            window.supplierTable = initModernDataTable({
                tableId: '#supplierTable',
                ajax: {
                    url: "{{ route('admin.suppliers.data') }}",
                },
                columns: [{
                        data: 'name'
                    },
                    {
                        data: 'api_url'
                    },
                    {
                        data: 'created_at'
                    },
                    {
                        data: 'status_badge',
                        orderable: false,
                        searchable: false,
                        className: 'text-center',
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

        $(document).on('click', '.deleteSuppliers', function() {
            let id = $(this).data('id');
            let row = $(this).closest('tr');

            confirmDelete(
                function() {
                    showLoader('Deleting Supplier…');

                    $.ajax({
                        url: "{{ route('admin.suppliers.destroy', ':id') }}".replace(':id', id),
                        type: "DELETE",
                        data: {
                            _token: "{{ csrf_token() }}"
                        },
                        success: function(response) {
                            Swal.close();
                            showSuccess(
                                'Deleted!',
                                response.message ?? 'Supplier deleted successfully.'
                            );
                            const dt = window.supplierTable.getInstance();
                            dt.row(row).remove().draw(false);
                        },
                        error: function(xhr) {
                            Swal.close();
                            showError(
                                'Failed!',
                                xhr.responseJSON?.message ?? 'Something went wrong'
                            );
                        }
                    });
                },
                'Delete Supplier?',
                'This action is permanent and cannot be undone.'
            );
        });

        $(document).on('change', '.status-toggle', function() {
            let id = $(this).data('id');
            let checkbox = $(this);
            let row = $(this).closest('tr');
            showLoader('Updating Status…');
            $.ajax({
                url: "{{ route('admin.suppliers.toggle-status', ':id') }}".replace(':id', id),
                type: 'POST',
                data: {
                    _token: '{{ csrf_token() }}'
                },
                success: function(response) {
                    Swal.close();
                    showSuccess(
                        'Updated!',
                        response.message ?? 'Status updated successfully.'
                    );
                },
                error: function(xhr) {
                    Swal.close();
                    checkbox.prop('checked', !checkbox.prop('checked'));
                    showError(
                        'Failed!',
                        xhr.responseJSON?.message ?? 'Failed to update status.'
                    );
                }
            });
        });
    </script>
@endpush
