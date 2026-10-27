$(document).ready(function () {
    var orderTableInstance = null;

    if ($('#orderTable').length > 0 && window.orderTable) {
        orderTableInstance = window.orderTable.getInstance ? window.orderTable.getInstance() : window.orderTable;
    }

    var config = window.OfferSyncConfig || {
        importUrl: "/admin/orders/import",
        stopUrl: "/admin/orders/stop-import",
        isRunningInitially: false
    };

    var token = $('meta[name="csrf-token"]').attr('content');

    if (config.isRunningInitially) {
        updateOrderImportUI(true);
    }

    $('#btnImportOrders').on('click', function (e) {
        e.preventDefault();
        updateOrderImportUI(true);

        $.post(config.importUrl, { _token: token }, function (res) {
            if (!res.status) {
                updateOrderImportUI(false);
                if (typeof showError === 'function') {
                    showError('Queue Conflict', res.message);
                }
            }
        }).fail(function () {
            updateOrderImportUI(false);
        });
    });

    $('#btnStopImport').on('click', function () {
        var $stopBtn = $(this);
        $stopBtn.prop('disabled', true);

        // The server already stops synchronously (stopImport() updates the sync
        // log row before responding) -- this used to only flip the button back
        // via a WebSocket event, which left "Syncing Orders..." stuck on screen
        // whenever that event was slow, missed, or the socket was down, until a
        // manual page refresh re-read the (already correct) state from the
        // server. Updating from this response directly removes that dependency.
        $.post(config.stopUrl, { _token: token }, function (res) {
            updateOrderImportUI(false);

            if (res && res.message && typeof showSuccess === 'function') {
                showSuccess('Stopped', res.message);
            }

            if (orderTableInstance) {
                orderTableInstance.ajax.reload(null, false);
            }
        }).fail(function () {
            updateOrderImportUI(false);
        }).always(function () {
            $stopBtn.prop('disabled', false);
        });
    });

    if (typeof Echo !== 'undefined') {
        Echo.channel('relograde-sync-channel')
            .listen('.RelogradeOrderSyncStatus', (payload) => {
                console.log("⚡ WebSocket Relograde Job Sync Signal:", payload);

                if (!payload || typeof payload.status === 'undefined') return;

                if (payload.status === 'running') {
                    updateOrderImportUI(true);
                }
                else if (payload.status === 'success') {
                    updateOrderImportUI(false);
                    if (typeof showSuccess === 'function') {
                        showSuccess('Synchronized!', payload.message);
                    }
                    if (orderTableInstance) {
                        orderTableInstance.ajax.reload(null, false);
                    }
                }
                else if (payload.status === 'stopped' || payload.status === 'failed') {
                    if (typeof Swal !== 'undefined') Swal.close();
                    updateOrderImportUI(false);

                    if (typeof showError === 'function') {
                        showError('Sync Interrupted', payload.message || 'Execution fault caught.');
                    }
                }
            });

        Echo.channel('g2g-orders-channel')
            .listen('.g2g.order.event', (data) => {
                console.log("⚡ Live Webhook Event Intercepted:", data);

                if (orderTableInstance) {
                    orderTableInstance.ajax.reload(null, false);
                }

                if (data.status === 'success' || data.event_type === 'completed') {
                    if (typeof showSuccess === 'function') {
                        showSuccess('Order Flow Alert', data.message);
                    }
                }

                if (data.balances && typeof window.updateLocalBalanceUI === 'function') {
                    window.updateLocalBalanceUI(data.balances);
                }
            });
    }

    function updateOrderImportUI(running) {
        var $btn = $('#btnImportOrders');
        if (running) {
            $btn.prop('disabled', true);
            $btn.html('<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span> Syncing Orders...');
            $('#btnStopImport').removeClass('d-none');
        } else {
            $btn.prop('disabled', false);
            $btn.html('<i class="bi bi-download me-1"></i> Import Orders');
            $('#btnStopImport').addClass('d-none');
        }
    }

    // Clipboard Copy Action
    document.querySelectorAll('.copy-btn').forEach(btn => {
        btn.addEventListener('click', function () {
            const input = document.querySelector(this.getAttribute('data-target'));
            if (!input || !input.value) {
                showError('Empty Segment!', 'Please generate or define a routing suffix token first.');
                return;
            }

            navigator.clipboard.writeText(input.value);
            const icon = this.querySelector('i');
            const txt = this.querySelector('span');

            let oldText = txt ? txt.textContent : '';
            let oldIconClass = icon ? icon.className : '';

            if (txt) txt.textContent = 'Copied!';
            if (icon) icon.className = 'bi bi-check-all text-success fw-bold';

            this.classList.add('animate__animated', 'animate__pulse');
            this.style.borderColor = '#10b981';
            this.style.color = '#10b981';

            setTimeout(() => {
                if (txt) txt.textContent = oldText;
                if (icon) icon.className = oldIconClass;

                this.classList.remove('animate__animated', 'animate__pulse');
                this.style.borderColor = '';
                this.style.color = '';
            }, 1800);
        });
    });
});