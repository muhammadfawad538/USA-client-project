function confirmDelete(callback, title = 'Delete item?', text = 'This action is permanent and cannot be undone.') {
    Swal.fire({
        html: `
            <div class="mswal-icon-wrapper delete-pulse">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" width="64" height="64" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" class="animated-trash">
                    <path d="M3 6h18M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2" class="trash-frame"/>
                    <line x1="10" y1="11" x2="10" y2="17" class="trash-line-1"/>
                    <line x1="14" y1="11" x2="14" y2="17" class="trash-line-2"/>
                </svg>
            </div>
            <div class="mswal-title">${title}</div>
            <div class="mswal-text">${text}</div>
        `,
        showCancelButton: true,
        confirmButtonText: 'Yes, delete',
        cancelButtonText: 'Cancel',
        reverseButtons: true,
        focusCancel: true,
        customClass: { popup: 'mswal-modern' }
    }).then(r => {
        if (r.isConfirmed) callback();
    });
}

function showLoader(text = 'Deleting product…') {
    Swal.fire({
        html: `
            <svg class="mswal-loader-svg" viewBox="0 0 52 52" fill="none" width="56" style="display:block;margin:0 auto 16px">
                <circle cx="26" cy="26" r="22" stroke="#e5e7eb" stroke-width="5"/>
                <path d="M26 4 A22 22 0 0 1 48 26" stroke="#3b82f6" stroke-width="5" stroke-linecap="round"/>
            </svg>
            <div class="mswal-title">${text}</div>
            <div class="mswal-text">Please wait…</div>
        `,
        showConfirmButton: false,
        allowOutsideClick: false,
        allowEscapeKey: false,
        customClass: { popup: 'mswal' }
    });
}

function showSuccess(title = 'Deleted!', msg = 'Product deleted successfully.') {
    Swal.fire({
        html: `
        <svg viewBox="0 0 100 100" width="72" fill="none"
            style="display:block;margin:0 auto 16px">
            <circle class="mswal-svg-check-ring"
                cx="50" cy="50" r="40"
                stroke="#10b981" stroke-width="5"/>
            <path class="mswal-svg-check-path"
                d="M28 52 L44 68 L72 34"
                stroke="#10b981" stroke-width="5"
                stroke-linecap="round" stroke-linejoin="round"/>
                </svg>
                <div class="mswal-title">${title}</div>
                <div class="mswal-text">${msg}</div>
                <div class="mswal-timer-track">
                    <div class="mswal-timer-bar"></div>
                </div>
            `,
        showConfirmButton: false,
        timer: 2200,
        customClass: {
            popup: 'mswal'
        }
    });
}

function showError(title = 'Failed!', msg = 'Something went wrong.') {
    Swal.fire({
        html: `
            <svg viewBox="0 0 100 100" width="72" fill="none"
                style="display:block;margin:0 auto 16px">
                <circle class="mswal-svg-check-ring"
                    cx="50" cy="50" r="40"
                    stroke="#ef4444" stroke-width="5"/>
                <path class="mswal-svg-check-path"
                    d="M34 34 L66 66 M66 34 L34 66"
                    stroke="#ef4444" stroke-width="5"
                    stroke-linecap="round"/>
            </svg>
            <div class="mswal-title">${title}</div>
            <div class="mswal-text">${msg}</div>
        `,
        showConfirmButton: true,
        confirmButtonText: 'OK',
        customClass: {
            popup: 'mswal'
        }
    });
}

function confirmSync(callback, title = 'Sync product?', text = 'This will queue the product for background marketplace synchronization.') {
    Swal.fire({
        html: `
            <svg viewBox="0 0 100 100" width="72" style="display:block;margin:0 auto 16px" fill="none">
                <circle cx="50" cy="50" r="40" stroke="#3b82f6" stroke-width="5"/>
                <path d="M30 50 A20 20 0 0 1 70 50" stroke="#3b82f6" stroke-width="5" stroke-linecap="round"/>
                <path d="M70 50 A20 20 0 0 1 30 50" stroke="#3b82f6" stroke-width="5" stroke-linecap="round"/>
                <path d="M65 40 L70 50 L80 48 M35 60 L30 50 L20 52" stroke="#3b82f6" stroke-width="5" stroke-linecap="round" stroke-linejoin="round"/>
            </svg>
            <div class="mswal-title">${title}</div>
            <div class="mswal-text">${text}</div>
        `,
        showCancelButton: true,
        confirmButtonText: 'Yes, sync',
        cancelButtonText: 'Cancel',
        reverseButtons: true,
        focusCancel: true,
        customClass: { popup: 'mswal' }
    }).then(r => {
        if (r.isConfirmed) callback();
    });

}
window.showToast = function (type = "success", title = "Success", message = "") {

    if (!$('.modern-toast-container').length) {
        $('body').append('<div class="modern-toast-container"></div>');
    }

    const config = {
        success: {
            icon: `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M4.5 12.75l6 6 9-13.5" /></svg>`,
            color: '#10b981',
            bg: '#f0fdf4'
        },
        error: {
            icon: `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" /></svg>`,
            color: '#ef4444',
            bg: '#fef2f2'
        },
        warning: {
            icon: `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m9-.75a9 9 0 11-18 0 9 9 0 0118 0zm-9 3.75h.008v.008H12v-.008z" /></svg>`,
            color: '#f59e0b',
            bg: '#fffbeb'
        },
        info: {
            icon: `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M11.25 11.25l.041-.02a.75.75 0 011.063.852l-.708 2.836a.75.75 0 001.063.852l.041-.021M21 12a9 9 0 11-18 0 9 9 0 0118 0zm-9-3.75h.008v.008H12v-.008z" /></svg>`,
            color: '#3b82f6',
            bg: '#eff6ff'
        }
    };

    const item = config[type] || config.success;

    const toast = $(`
        <div class="modern-toast">
            <div class="toast-left-border" style="background: ${item.color}"></div>
            <div class="toast-icon-wrapper" style="color: ${item.color}; background: ${item.bg}">
                ${item.icon}
            </div>
            <div class="toast-content-wrapper">
                <div class="toast-title">${title}</div>
                <div class="toast-message">${message}</div>
            </div>
            <button class="toast-close-btn">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" /></svg>
            </button>
            <div class="toast-progress-bar" style="background: ${item.color}"></div>
        </div>
    `);

    $('.modern-toast-container').append(toast);

    setTimeout(() => {
        toast.addClass('show');
    }, 50);

    function hideToast() {
        toast.removeClass('show').addClass('hide');
        setTimeout(() => {
            toast.remove();
        }, 400);
    }

    toast.find('.toast-close-btn').on('click', hideToast);

    let autoCloseTimeout = setTimeout(hideToast, 5000);

    toast.on('mouseenter', () => {
        clearTimeout(autoCloseTimeout);
    }).on('mouseleave', () => {
        autoCloseTimeout = setTimeout(hideToast, 2000);
    });
};

function setButtonLoading(btn, loading = true) {
    if (!btn.length) {
        return;
    }

    const btnText = btn.find('.btn-text');
    const btnSpinner = btn.find('.btn-spinner');

    if (loading) {
        btn.prop('disabled', true);
        btnText.addClass('d-none');
        btnSpinner.removeClass('d-none');
    } else {
        btn.prop('disabled', false);
        btnText.removeClass('d-none');
        btnSpinner.addClass('d-none');
    }
}

window.initAdvancedFormValidation = function (formSelector, rules = {}, messages = {}, options = {}) {
    const formObj = $(formSelector);

    if (!formObj.length) {
        return;
    }

    const btn = formObj.find('button[type="submit"][data-loading]');

    const isReload = formObj.attr('isReload');
    formObj.validate({
        ignore: [],
        rules: rules,
        messages: messages,
        errorElement: 'span',
        errorClass: 'text-danger small mt-1 d-block',
        errorPlacement: function (error, element) {
            error.addClass('text-danger small mt-1 d-block');
            if (element.parent().hasClass('input-group')) {
                error.insertAfter(element.parent());
            } else if (element.parent().hasClass('saas-input-group')) {
                error.insertAfter(element.parent());
            } else {
                error.insertAfter(element);
            }
        },
        highlight: function (element) {
            $(element).addClass('is-invalid border-danger');
        },
        unhighlight: function (element) {
            $(element).removeClass('is-invalid border-danger');
        },
        invalidHandler: function () { },
        submitHandler: function (form) {
            formObj.find('.server-error').remove();
            formObj.find('.is-invalid').removeClass('is-invalid border-danger');
            let formData = new FormData(form);
            setButtonLoading(btn, true);
            $.ajax({
                url: form.action,
                method: form.method,
                data: formData,
                processData: false,
                contentType: false,
                success: function (response) {
                    showToast('success', 'Success', response.message);
                    setTimeout(() => {
                        if (response.redirect) {
                            window.location.href = response.redirect;
                            return;
                        }

                        if (isReload) {
                            window.location.href = isReload;
                            return;
                        }
                        location.reload();
                    }, 1500);
                },
                error: function (xhr) {
                    if (xhr.status === 422 && xhr.responseJSON?.errors) {
                        $.each(xhr.responseJSON.errors, function (field, messages) {
                            let input = formObj.find(`[name="${field}"]`);
                            input.addClass('is-invalid border-danger');
                            input.nextAll('.server-error').remove();
                            if (input.parent().hasClass('input-group')) {
                                input.parent().after(
                                    `<span class="server-error text-danger small d-block mt-1">${messages[0]}</span>`
                                );
                            } else {
                                input.after(
                                    `<span class="server-error text-danger small d-block mt-1">${messages[0]}</span>`
                                );
                            }
                        }
                        );
                        return;
                    }
                    showToast('error', 'Error', xhr.responseJSON?.message || 'Something went wrong',);
                },
                complete: function () {
                    setButtonLoading(btn, false);
                }
            });
            return false;
        },
        ...options
    });
};

$(document).ready(function () {
    $('.g2g-sub-toggle').on('click', function (e) {
        if ($('#g2gSidebar').hasClass('collapsed')) {
            e.preventDefault();
            return;
        }
        e.preventDefault();
        $(this).next('.g2g-submenu').slideToggle(200);
        $(this).find('.g2g-arrow').toggleClass('is-rotate');
    });

    function isMobile() {
        return window.innerWidth < 768;
    }

    function openMobileSidebar() {
        const sidebar = $('#g2gSidebar');
        sidebar.addClass('mobile-open');
        $('.sidebar-backdrop').addClass('show');
        $('body').css('overflow', 'hidden');
    }

    function closeMobileSidebar() {
        const sidebar = $('#g2gSidebar');
        sidebar.removeClass('mobile-open');
        $('.sidebar-backdrop').removeClass('show');
        $('body').css('overflow', '');
    }

    $('#toggleSidebar').on('click', function (e) {
        e.preventDefault();

        if (isMobile()) {
            const sidebar = $('#g2gSidebar');
            if (sidebar.hasClass('mobile-open')) {
                closeMobileSidebar();
            } else {
                openMobileSidebar();
            }
            return;
        }

        const sidebar = $('#g2gSidebar');
        const content = $('.content');

        sidebar.toggleClass('collapsed');
        content.toggleClass('expanded');

        if (sidebar.hasClass('collapsed')) {
            $('.g2g-submenu').css('display', '');
            $('.g2g-arrow').removeClass('is-rotate');
        }

        localStorage.setItem('g2gSidebarCollapsed', sidebar.hasClass('collapsed'));

        setTimeout(function () {
            if (window.jQuery && $.fn.DataTable) {
                $.fn.dataTable.tables({
                    visible: true,
                    api: true
                }).columns.adjust();
            }
        }, 250);
    });

    $(document).on('click', '.sidebar-backdrop', function () {
        closeMobileSidebar();
    });

    if (localStorage.getItem('g2gSidebarCollapsed') === 'true' && !isMobile()) {
        $('#g2gSidebar').addClass('collapsed');
        $('.content').addClass('expanded');
    }

    $(window).on('resize', function () {
        if (!isMobile()) {
            closeMobileSidebar();
        }
    });
});
