$(document).ready(function () {
    var table = null;
    var currentRowToDelete = null;

    if ($('#offerTable').length > 0 && window.offerTable) {
        table = window.offerTable.getInstance();
    }

    var config = window.OfferSyncConfig || {
        importUrl: "/admin/g2g-offers/import",
        stopUrl: "/admin/g2g-offers/stop-import",
        isRunningInitially: false
    };

    var token = $('meta[name="csrf-token"]').attr('content');

    var getTableInstance = function () {
        if (window.offerTable) {
            return window.offerTable.getInstance ? window.offerTable.getInstance() : window.offerTable;
        }
        return table;
    };

    if (config.isRunningInitially) {
        updateImportUI(true);
    }

    $('#btnImportProducts').on('click', function () {
        updateImportUI(true);
        $.post(config.importUrl, { _token: token }, function (res) {
            if (!res.status) {
                updateImportUI(false);
                if (typeof Swal !== 'undefined') Swal.fire({ icon: 'warning', title: res.message, timer: 2000, showConfirmButton: false });
            }
        }).fail(function () {
            updateImportUI(false);
        });
    });

    $('#btnStopImport').on('click', function () {
        $.post(config.stopUrl, { _token: token });
    });

    $(document).on('click', '.deleteOffer', function () {
        let deleteUrl = $(this).data('url');
        let offerTitle = $(this).data('title');

        currentRowToDelete = $(this).closest('tr');

        if (!offerTitle || offerTitle === "") {
            offerTitle = "this offer";
        }

        confirmDelete(
            function () {
                showLoader('Initiating deletion process...');

                $.ajax({
                    url: deleteUrl,
                    type: "DELETE",
                    data: {
                        _token: token
                    },
                    success: function (response) {
                        if (typeof showLoader === 'function') {
                            showLoader('Connecting to live server for verification...');
                        }
                    },
                    error: function (xhr) {
                        Swal.close();
                        currentRowToDelete = null;
                        if (typeof showError === 'function') {
                            showError('Failed!', xhr.responseJSON?.message ?? 'Something went wrong');
                        }
                    }
                });
            },
            'Delete G2G Offer?',
            `Are you sure you want to permanently delete <span class="mswal-highlight">"${offerTitle}"</span>? This will also remove the live listing from G2G Marketplace.`
        );
    });

    if (typeof window.Echo !== 'undefined') {
        window.Echo.channel('g2g-sync-channel')
            .listen('.G2GOfferSyncStatus', (payload) => {
                console.log("WebSocket G2G Offers Sync Live Data:", payload);

                if (!payload || typeof payload.status === 'undefined') {
                    return;
                }

                var dt = getTableInstance();

                if (payload.status === 'running') {
                    if (payload.message && payload.message.includes('Verifying and removing')) {
                        if (typeof showLoader === 'function') {
                            showLoader(payload.message);
                        }
                        return;
                    }
                    updateImportUI(true);
                }
                else if (payload.status === 'success') {
                    if (payload.message && payload.message.includes('removed from the store')) {
                        Swal.close();
                        if (typeof showSuccess === 'function') showSuccess('Deleted!', payload.message);
                        if (dt && currentRowToDelete) {
                            dt.row(currentRowToDelete).remove().draw(false);
                        }
                        currentRowToDelete = null;
                        return;
                    }

                    updateImportUI(false);

                    if (dt && typeof dt.ajax === 'function') {
                        dt.ajax.reload(null, false);
                    } else if ($.fn.DataTable.isDataTable('#offerTable')) {
                        $('#offerTable').DataTable().ajax.reload(null, false);
                    }

                    if (typeof showSuccess === 'function') showSuccess('Success!', payload.message);
                }
                else if (payload.status === 'stopped' || payload.status === 'failed') {
                    Swal.close();
                    updateImportUI(false);
                    currentRowToDelete = null;

                    if (dt && typeof dt.ajax === 'function') {
                        dt.ajax.reload(null, false);
                    } else if ($.fn.DataTable.isDataTable('#offerTable')) {
                        $('#offerTable').DataTable().ajax.reload(null, false);
                    }

                    if (typeof showError === 'function') {
                        showError('Sync Failed', payload.message || 'Product ID is missing or invalid.');
                    }
                }
            });
    }

    function updateImportUI(running) {
        if (running) {
            $('#btnImportProducts').prop('disabled', true);
            $('#btnImportProducts .spinner-border').removeClass('d-none');
            $('#btnImportProducts .btn-text').html('Importing...');
            $('#btnStopImport').removeClass('d-none');
        } else {
            $('#btnImportProducts').prop('disabled', false);
            $('#btnImportProducts .spinner-border').addClass('d-none');
            $('#btnImportProducts .btn-text').html('<i class="bi bi-download"></i> Import');
            $('#btnStopImport').addClass('d-none');
        }
    }
});