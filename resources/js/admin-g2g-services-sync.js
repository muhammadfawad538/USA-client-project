$(document).ready(function () {
    var routes = window.G2GServicesConfig || {
        importUrl: "/admin/g2g-services/import",
        dataUrl: "/admin/g2g-services/data",
        isRunningInitially: false
    };

    var token = $('meta[name="csrf-token"]').attr('content');

    function loadServices() {
        $('#cardLoader').show();

        $.ajax({
            url: routes.dataUrl,
            type: "GET",
            data: { _token: token },
            dataType: "json",
            success: function (response) {
                $('#cardLoader').hide();
                let container = $('#servicesContainer');
                container.find('.g2g-grid-item').remove();

                if (response.data && response.data.length > 0) {
                    response.data.forEach(function (service) {
                        let categoriesHtml = '';
                        if (service.categories && service.categories.length > 0) {
                            service.categories.forEach(function (cat) {
                                categoriesHtml += `
                                    <div class="g2g-card__category-item">
                                        <div class="g2g-card__category-indicator"></div>
                                        <span class="g2g-card__category-name">${cat.category_name}</span>
                                        <i class="bi bi-arrow-right-short g2g-card__category-arrow"></i>
                                    </div>`;
                            });
                        } else {
                            categoriesHtml = `
                                <div class="g2g-card__empty-state">
                                    <i class="bi bi-inbox me-2"></i>No categories mapped yet
                                </div>`;
                        }

                        let cardHtml = `
                            <div class="col g2g-grid-item">
                                <article class="g2g-card">
                                    <div class="g2g-card__body">
                                        <div class="g2g-card__icon-wrapper">
                                            <i class="bi bi-box-seam-fill"></i>
                                        </div>
                                        <div class="g2g-card__meta">
                                            <h4 class="g2g-card__title" title="${service.service_name}">${service.service_name}</h4>
                                            <div class="g2g-card__date">
                                                <i class="bi bi-clock-history me-1"></i> ${service.created_at}
                                            </div>
                                        </div>
                                    </div>
                                    <div class="g2g-card__footer">
                                        <div class="g2g-card__footer-header">
                                            <span class="g2g-card__footer-title">Active Categories</span>
                                            <span class="g2g-card__badge">${service.categories.length}</span>
                                        </div>
                                        <div class="g2g-card__categories-list custom-scrollbar">
                                            ${categoriesHtml}
                                        </div>
                                    </div>
                                </article>
                            </div>`;
                        container.append(cardHtml);
                    });
                } else {
                    container.append(`
                        <div class="col-12 g2g-grid-item d-flex align-items-center justify-content-center custom-glow-container" style="animation: superFadeIn 0.8s cubic-bezier(0.16, 1, 0.3, 1) forwards;">
                            <div class="text-center d-flex flex-column align-items-center justify-content-center position-relative setup-content-box">
                                <div class="mb-4 position-relative d-flex align-items-center justify-content-center custom-neon-icon-box">
                                    <div class="pulse-ring"></div>
                                    <i class="bi bi-database-exclamation"></i>
                                </div>
                                <h4 class="fw-bold mb-2 custom-glass-heading">No Services Synchronized</h4>
                                <p class="mb-0 px-4 custom-glass-p">
                                    We scanned your marketplace but couldn't find any active services. Try tweaking your filters or trigger a manual sync.
                                </p>
                            </div>
                        </div>
                    `);
                }
            },
            error: function () {
                $('#cardLoader').hide();
                console.error('Failed to load services.');
            }
        });
    }

    loadServices();

    if (routes.isRunningInitially) {
        updateServicesUI(true);
    }

    $('#btnImportServices').on('click', function () {
        updateServicesUI(true);

        $.post(routes.importUrl, { _token: token }, function (res) {
            if (!res.status) {
                updateServicesUI(false);
                if (typeof Swal !== 'undefined') {
                    Swal.fire({ icon: 'warning', title: res.message, timer: 2000, showConfirmButton: false });
                }
            }
        }).fail(function () {
            updateServicesUI(false);
        });
    });

    if (typeof Echo !== 'undefined') {
        Echo.channel('g2g-services-sync-channel')
            .listen('.G2GServiceSyncStatus', (data) => {
                console.log("G2G WebSocket Data Received:", data);

                if (data.status === 'running') {
                    updateServicesUI(true);
                }
                else if (data.status === 'success') {
                    updateServicesUI(false);

                    if (typeof showSuccess === 'function') {
                        showSuccess('Success!', data.message);
                    } else if (typeof Swal !== 'undefined') {
                        Swal.fire({ icon: 'success', title: data.message, timer: 2000, showConfirmButton: false });
                    }

                    loadServices();
                }
                else if (data.status === 'failed') {
                    updateServicesUI(false);
                    if (typeof Swal !== 'undefined') {
                        Swal.fire({ icon: 'error', title: data.message, timer: 2000, showConfirmButton: false });
                    }
                }
            });
    }

    function updateServicesUI(running) {
        let btn = $('#btnImportServices');
        if (running) {
            btn.prop('disabled', true);
            btn.find('.spinner-border').removeClass('d-none');
            btn.find('.btn-text').html('Syncing...');
        } else {
            btn.prop('disabled', false);
            btn.find('.spinner-border').addClass('d-none');
            btn.find('.btn-text').html('<i class="bi bi-download"></i> Sync Services');
        }
    }
});