$(document).ready(function () {
    var table = null;
    if ($('#productTable').length > 0 && window.productTable) {
        table = window.productTable.getInstance();
    }

    var config = window.ProductSyncConfig || {};
    var token = config.csrfToken || $('meta[name="csrf-token"]').attr('content');

    let bulkActiveSyncIds = [];
    let bulkCompletedCount = 0;
    let singleActiveSyncId = null;

    if (config.isRunningInitially) {
        updateImportUI(true);
    }

    function updateBulkSyncButton() {
        if (!window.productTable || typeof window.productTable.getCheckedIds !== 'function') return;

        const checkedIds = window.productTable.getCheckedIds();
        const totalChecked = checkedIds.length;
        const $syncBtn = $("#btnSyncSelected");

        if (totalChecked > 0) {
            $('#selectedCount').text(totalChecked);
            $syncBtn.removeClass('d-none');
        } else {
            $syncBtn.addClass('d-none');
        }
    }

    $(document).on('vs:checkbox-updated', function (e) {
        if (!window.productTable) return;

        let checkedIds = window.productTable.getCheckedIds();
        /*
            if (checkedIds.length > 10) {
                checkedIds.pop();
                window.productTable.setCheckedIds(checkedIds);
                window.productTable.syncCheckboxesWithMemory();
                Swal.fire({
                    html: `
                        <svg viewBox="0 0 100 100" width="72" fill="none" style="display:block;margin:0 auto 16px">
                            <circle cx="50" cy="50" r="40" stroke="#ef4444" stroke-width="5"/>
                            <path d="M34 34 L66 66 M66 34 L34 66" stroke="#ef4444" stroke-width="5" stroke-linecap="round"/>
                        </svg>
                        <div class="mswal-title">Selection Limit Exceeded</div>
                        <div class="mswal-text">Global limit is 10 products maximum across ALL pages. Last selection has been reverted.</div>
                    `,
                    confirmButtonText: 'OK',
                    customClass: { popup: 'mswal' }
                });
            }
            */
        setTimeout(updateBulkSyncButton, 50);
    });

    $('#productTable').on('draw.dt', function () {
        setTimeout(updateBulkSyncButton, 50);
    });

    function handleBulkItemCompletion() {
        bulkCompletedCount++;
        const total = bulkActiveSyncIds.length;
        const percentage = Math.round((bulkCompletedCount / total) * 100);

        $('#syncProgressBar').css('width', percentage + '%');
        $('#syncPercentBadge').text(percentage + '%');

        if (bulkCompletedCount >= total) {
            $('#modalGlobalSpinner').hide();
            $('#btnCloseSyncModal').prop('disabled', false);
            $('#btnFinalClose').fadeIn();

            $('#syncProgressBar').css('background-color', '#10b981');
            $('#syncProgressText').html('<span class="text-success fw-bold">All concurrent stream instances finished processing.</span>');

            if (window.productTable && typeof window.productTable.clearCheckedIds === 'function') {
                window.productTable.clearCheckedIds();
            }

            if (table) table.ajax.reload(null, false);
            bulkActiveSyncIds = [];
        }
    }

    $(document).on('click', '#btnSyncSelected', function () {
        const idsToSync = window.productTable.getCheckedIds();
        if (idsToSync.length === 0) return;

        // if (idsToSync.length > 10) {
        //     showError('Limit Exceeded', 'You can select a maximum of 10 products for live bulk sync.');
        //     return;
        // }

        Swal.fire({
            html: `
                <svg viewBox="0 0 100 100" width="72" style="display:block;margin:0 auto 16px" fill="none">
                    <circle cx="50" cy="50" r="40" stroke="#0f172a" stroke-width="5"/>
                    <path d="M30 50 A20 20 0 0 1 70 50" stroke="#0f172a" stroke-width="5" stroke-linecap="round"/>
                    <path d="M70 50 A20 20 0 0 1 30 50" stroke="#0f172a" stroke-width="5" stroke-linecap="round"/>
                    <path d="M65 40 L70 50 L80 48 M35 60 L30 50 L20 52" stroke="#0f172a" stroke-width="5" stroke-linecap="round" stroke-linejoin="round"/>
                </svg>
                <div class="mswal-title">Initialize Build Pipeline?</div>
                <div class="mswal-text">Are you sure you want to broadcast pipeline sync commands for ${idsToSync.length} items?</div>
            `,
            showCancelButton: true,
            confirmButtonText: 'Deploy Batch',
            cancelButtonText: 'Cancel',
            reverseButtons: true,
            focusCancel: true,
            customClass: { popup: 'mswal' }
        }).then((result) => {
            if (result.isConfirmed) {
                bulkActiveSyncIds = idsToSync.map(String);
                bulkCompletedCount = 0;
                singleActiveSyncId = null;

                $('.sync-items-container').empty();
                $('#syncProgressBar').css('width', '0%').removeClass('bg-success').addClass('bg-primary');
                $('#syncPercentBadge').text('0%');
                $('#syncProgressText').text('Initializing network cluster nodes...');
                $('#btnCloseSyncModal').prop('disabled', true);
                $('#btnFinalClose').hide();
                $('#modalGlobalSpinner').show();

                // એરર ટર્મિનલ બ્લોક સાથેનો મોર્ડન નવો લેઆઉટ ઇન્જેક્શન
                bulkActiveSyncIds.forEach(id => {
                    $('.sync-items-container').append(`
                        <div class="dev-sync-card-wrapper pending" id="sync-card-${id}">
                            <div class="dev-card-main-row">
                                <span class="sync-p-name" id="sync-name-${id}">Product ID: #${id}</span>
                                <span class="dev-status-badge" id="sync-icon-${id}">Pending</span>
                            </div>
                            <div class="dev-console-error-log" id="sync-err-block-${id}"></div>
                        </div>
                    `);
                });

                const bulkModal = new bootstrap.Modal(document.getElementById('bulkSyncModal'));
                bulkModal.show();

                $.ajax({
                    url: config.bulkSyncUrl || "/admin/products/bulk-sync-to-g2g",
                    type: "POST",
                    data: { _token: token, ids: idsToSync },
                    success: function (response) {
                        if (response.status) {
                            response.products.forEach(prod => {
                                $(`#sync-name-${prod.id}`).text(prod.name);
                            });
                            $('#syncProgressText').text(`0 of ${bulkActiveSyncIds.length} synced. Stream nodes online...`);
                        }
                    },
                    error: function (xhr) {
                        bulkModal.hide();
                        showError('Error!', xhr.responseJSON?.message ?? 'Critical ajax stack overflow.');
                    }
                });
            }
        });
    });

    $(document).on('click', '.syncProduct', function () {
        const id = $(this).data('id');
        confirmSync(function () {
            showLoader('Connecting to Live Sync Pipeline...');

            singleActiveSyncId = String(id);
            bulkActiveSyncIds = [];

            $.ajax({
                url: config.syncG2gUrl ? config.syncG2gUrl.replace(':id', id) : `/admin/products/sync-to-g2g/${id}`,
                type: "POST",
                data: { _token: token },
                error: function (xhr) {
                    if (typeof Swal !== 'undefined') Swal.close();
                    singleActiveSyncId = null;
                    showError('Execution Failure', xhr.responseJSON?.message ?? 'Network pipeline fault.');
                }
            });
        });
    });


    if (typeof Echo !== 'undefined') {
        Echo.channel('g2g-sync-channel')
            .listen('.SingleProductSyncStatus', (e) => {
                console.log("WebSocket Node Catch:", e);

                const targetId = String(e.productId);
                const status = String(e.status).toLowerCase();
                const message = e.message || '';

                if (singleActiveSyncId && singleActiveSyncId === targetId) {
                    if (status === 'running') {
                        if (typeof showLoader === 'function') showLoader(message);
                    }
                    else if (status === 'success') {
                        if (typeof Swal !== 'undefined') Swal.close();
                        if (typeof showSuccess === 'function') showSuccess('Success!', message);
                        if (table) table.ajax.reload(null, false);
                        singleActiveSyncId = null;
                    }
                    else if (status === 'failed' || status === 'error') {
                        if (typeof Swal !== 'undefined') Swal.close();
                        if (typeof showError === 'function') showError('Sync Error', message);
                        singleActiveSyncId = null;
                    }
                }

                if (bulkActiveSyncIds.length > 0 && bulkActiveSyncIds.includes(targetId)) {
                    const card = $(`#sync-card-${targetId}`);
                    const iconEl = $(`#sync-icon-${targetId}`);
                    const errBlock = $(`#sync-err-block-${targetId}`);

                    card.removeClass('pending running success failed').addClass(status);

                    if (status === 'running') {
                        iconEl.html('Syncing');
                        errBlock.hide().empty();
                    }
                    else if (status === 'success') {
                        if (!card.data('completed')) {
                            card.data('completed', true);
                            iconEl.html('Success');
                            errBlock.hide().empty();
                            handleBulkItemCompletion();
                        }
                    }
                    else if (status === 'failed' || status === 'error') {
                        if (!card.data('completed')) {
                            card.data('completed', true);
                            iconEl.html('Failed');
                            errBlock.html(`<i class="bi bi-terminal-x me-1"></i> ${message}`).slideDown(250);

                            handleBulkItemCompletion();
                        }
                    }
                }
            });
    }

    $(document).on('click', '.deleteProduct', function () {
        let id = $(this).data('id');
        let row = $(this).closest('tr');
        confirmDelete(function () {
            showLoader('Deleting Product...');
            $.ajax({
                url: config.deleteUrl ? config.deleteUrl.replace(':id', id) : `/admin/products/delete/${id}`,
                type: "DELETE",
                data: { _token: token },
                success: function (response) {
                    Swal.close();
                    showSuccess('Deleted!', response.message);
                    if (table) table.row(row).remove().draw(false);
                },
                error: function (xhr) {
                    Swal.close();
                    showError('Failed!', xhr.responseJSON?.message ?? 'Something went wrong');
                }
            });
        });
    });

    if (typeof window.Echo !== 'undefined' && config.importUrl) {
        window.Echo.channel('relograde-sync-channel')
            .listen('.ProductSyncStatus', (data) => {
                if (data.status === 'running') updateImportUI(true);
                else if (data.status === 'success') {
                    updateImportUI(false);
                    if (table) table.ajax.reload(null, false);
                    showSuccess('Success!', data.message);
                } else if (data.status === 'stopped' || data.status === 'failed') {
                    updateImportUI(false);
                    if (table) table.ajax.reload(null, false);
                    Swal.fire({ icon: 'info', title: data.message, timer: 2000, showConfirmButton: false });
                }
            });
    }

    $('#btnImportProducts').on('click', function () {
        updateImportUI(true);
        $.post(config.importUrl, { _token: token }, function (res) {
            if (!res.status) {
                updateImportUI(false);
                Swal.fire({ icon: 'warning', title: res.message, timer: 2000, showConfirmButton: false });
            }
        }).fail(function () { updateImportUI(false); });
    });

    $('#btnStopImport').on('click', function () { $.post(config.stopUrl, { _token: token }); });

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

    updateBulkSyncButton();
});