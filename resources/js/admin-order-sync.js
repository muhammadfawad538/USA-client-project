$(document).ready(function () {
    var table = null;
    var currentRowToDelete = null; 

    if ($('#ordersTable').length > 0 && window.ordersTable) {
        table = window.ordersTable.getInstance ? window.ordersTable.getInstance() : window.ordersTable;
    }

    var config = window.OfferSyncConfig || {
        importUrl: "/admin/g2g-orders/import",
        stopUrl: "/admin/g2g-offers/stop-import", 
        isRunningInitially: false
    };

    var token = $('meta[name="csrf-token"]').attr('content');

    var getTableInstance = function () {
        if (window.ordersTable) {
            return window.ordersTable.getInstance ? window.ordersTable.getInstance() : window.ordersTable;
        }
        return table;
    };

    if (config.isRunningInitially) {
        updateOrderImportUI(true);
    }

    $('#btnImportOrders').on('click', function () {
        updateOrderImportUI(true);
        $.post(config.importUrl, { _token: token }, function (res) {
            if (!res.status) {
                updateOrderImportUI(false);
                if (typeof Swal !== 'undefined') {
                    Swal.fire({ 
                        icon: 'warning', 
                        title: res.message, 
                        timer: 2500, 
                        showConfirmButton: false 
                    });
                }
            }
        }).fail(function () {
            updateOrderImportUI(false);
        });
    });

    $('#btnStopImport').on('click', function () {
        $.post(config.stopUrl, { _token: token });
    });

    if (typeof window.Echo !== 'undefined') {
        window.Echo.channel('g2g-sync-channel')
            .listen('.G2GOfferSyncStatus', (payload) => {
                console.log("WebSocket G2G Orders Sync Live Data:", payload);
                
                if (!payload || typeof payload.status === 'undefined') {
                    return; 
                }

                var dt = getTableInstance();

                if (payload.status === 'running') {
                    if (payload.message && payload.message.toLowerCase().includes('order')) {
                        updateOrderImportUI(true);
                    }
                }
                else if (payload.status === 'success') {
                    if (payload.message && payload.message.toLowerCase().includes('order')) {
                        updateOrderImportUI(false);
                        if (typeof showSuccess === 'function') {
                            showSuccess('Success!', payload.message);
                        }
                        if (dt) {
                            dt.ajax.reload(null, false);
                        }
                    }
                }
                else if (payload.status === 'stopped' || payload.status === 'failed') {
                    if (payload.message && payload.message.toLowerCase().includes('order')) {
                        if (typeof Swal !== 'undefined') Swal.close(); 
                        updateOrderImportUI(false);
                        
                        if (typeof showError === 'function') {
                            showError('Sync Stopped/Failed', payload.message || 'Orders pipeline encountered an execution fault.');
                        }
                    }
                }
            });
    }

    function updateOrderImportUI(running) {
        if (running) {
            $('#btnImportOrders').prop('disabled', true);
            $('#btnImportOrders .spinner-border').removeClass('d-none');
            $('#btnImportOrders .btn-text').html('Syncing Orders...');
            $('#btnStopImport').removeClass('d-none');
        } else {
            $('#btnImportOrders').prop('disabled', false);
            $('#btnImportOrders .spinner-border').addClass('d-none');
            $('#btnImportOrders .btn-text').html('<i class="bi bi-download"></i> Import Orders');
            $('#btnStopImport').addClass('d-none');
        }
    }
});