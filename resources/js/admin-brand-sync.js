$(document).ready(function() {
    var table = null;
    if ($('#brandTable').length > 0 && window.brandTable) {
        table = window.brandTable.getInstance();
    }

    var routes = window.BrandSyncConfig || {
        importUrl: "/admin/brands/import",
        stopUrl: "/admin/brands/stop",
        isRunningInitially: false
    };

    var token = $('meta[name="csrf-token"]').attr('content');

    if (routes.isRunningInitially) {
        updateImportUI(true);
    }

    $('#btnImportProducts').on('click', function() {
        updateImportUI(true); 
        $.post(routes.importUrl, { _token: token }, function(res) {
            if (!res.status) {
                updateImportUI(false);
                if(typeof Swal !== 'undefined') Swal.fire({ icon: 'warning', title: res.message, timer: 2000, showConfirmButton: false });
            }
        }).fail(function() {
            updateImportUI(false);
        });
    });

    $('#btnStopImport').on('click', function() {
        $.post(routes.stopUrl, { _token: token });
    });

    if (typeof Echo !== 'undefined') {
        Echo.channel('relograde-sync-channel')
            .listen('.BrandSyncStatus', (data) => {
                console.log("WebSocket Sync Data:", data);

                if (data.status === 'running') {
                    updateImportUI(true);
                } 
                else if (data.status === 'success') {
                    updateImportUI(false); 
                    if(table) table.ajax.reload(null, false); 
                    if(typeof showSuccess === 'function') showSuccess('Success!', data.message);
                } 
                else if (data.status === 'stopped' || data.status === 'failed') {
                    updateImportUI(false); 
                    if(table) table.ajax.reload(null, false);
                    if(typeof Swal !== 'undefined') {
                        Swal.fire({ icon: 'info', title: data.message, timer: 2000, showConfirmButton: false });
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