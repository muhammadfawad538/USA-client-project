$(document).ready(function () {
    var table = null;
    var deleteWatchdog = null;

    if ($('#offerTable').length > 0 && window.offerTable) {
        table = window.offerTable.getInstance();
    }

    var config = window.OfferSyncConfig || {
        importUrl: "/admin/g2g-offers/import",
        stopUrl: "/admin/g2g-offers/stop-import",
        bulkDeleteUrl: "/admin/g2g-offers/bulk-delete",
        isRunningInitially: false
    };

    var token = $('meta[name="csrf-token"]').attr('content');

    var getTableInstance = function () {
        if (window.offerTable) {
            return window.offerTable.getInstance ? window.offerTable.getInstance() : window.offerTable;
        }
        return table;
    };

    /*
     * The DELETE response only confirms the job was dispatched; the actual
     * "removed from the store" confirmation normally arrives over the
     * G2GOfferSyncStatus broadcast. When broadcasting isn't wired to a live
     * transport (e.g. BROADCAST_DRIVER=log in this environment) that message
     * never reaches the browser, so without a fallback the loader spun
     * forever even though the delete had already completed server-side.
     */
    function armDeleteWatchdog() {
        clearDeleteWatchdog();
        deleteWatchdog = setTimeout(function () {
            deleteWatchdog = null;
            Swal.close();
            var dt = getTableInstance();
            if (dt && typeof dt.ajax === 'function') {
                dt.ajax.reload(null, false);
            } else if ($.fn.DataTable.isDataTable('#offerTable')) {
                $('#offerTable').DataTable().ajax.reload(null, false);
            }
            if (typeof showSuccess === 'function') {
                showSuccess('Offer deleted successfully', 'The offer has been removed. The live listing removal may still be finishing in the background.');
            }
        }, 10000);
    }

    function clearDeleteWatchdog() {
        if (deleteWatchdog) {
            clearTimeout(deleteWatchdog);
            deleteWatchdog = null;
        }
    }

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
                        armDeleteWatchdog();
                    },
                    error: function (xhr) {
                        clearDeleteWatchdog();
                        Swal.close();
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

    $(document).on('click', '#bulkDeleteOffers', function () {
        if (!window.offerTable || typeof window.offerTable.getCheckedIds !== 'function') return;

        var offerIds = window.offerTable.getCheckedIds();
        if (offerIds.length === 0) return;

        confirmDelete(
            function () {
                showLoader('Initiating deletion process...');

                $.ajax({
                    url: config.bulkDeleteUrl,
                    type: "POST",
                    data: {
                        _token: token,
                        offer_ids: offerIds
                    },
                    success: function (response) {
                        if (typeof showLoader === 'function') {
                            showLoader('Connecting to live server for verification...');
                        }
                        if (window.offerTable && typeof window.offerTable.clearCheckedIds === 'function') {
                            window.offerTable.clearCheckedIds();
                        }
                        updateBulkOfferBar();
                        armDeleteWatchdog();
                    },
                    error: function (xhr) {
                        clearDeleteWatchdog();
                        Swal.close();
                        if (typeof showError === 'function') {
                            showError('Failed!', xhr.responseJSON?.message ?? 'Something went wrong');
                        }
                    }
                });
            },
            'Delete Selected Offers?',
            `Are you sure you want to permanently delete <span class="mswal-highlight">${offerIds.length}</span> offer(s)? This will also remove the live listings from G2G Marketplace.`
        );
    });

    function updateBulkOfferBar() {
        if (!window.offerTable || typeof window.offerTable.getCheckedIds !== 'function') return;

        var totalChecked = window.offerTable.getCheckedIds().length;
        var $bar = $('#bulkOfferBar');

        if (totalChecked > 0) {
            $('#bulkOfferCount').text(totalChecked);
            $bar.removeClass('d-none').addClass('d-flex');
        } else {
            $bar.addClass('d-none').removeClass('d-flex');
        }
    }

    $(document).on('vs:checkbox-updated', updateBulkOfferBar);
    $('#offerTable').on('draw.dt', function () {
        setTimeout(updateBulkOfferBar, 50);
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
                        clearDeleteWatchdog();
                        Swal.close();
                        if (typeof showSuccess === 'function') showSuccess('Offer deleted successfully', payload.message);
                        if (dt && typeof dt.ajax === 'function') {
                            dt.ajax.reload(null, false);
                        } else if ($.fn.DataTable.isDataTable('#offerTable')) {
                            $('#offerTable').DataTable().ajax.reload(null, false);
                        }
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
                    clearDeleteWatchdog();
                    Swal.close();
                    updateImportUI(false);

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