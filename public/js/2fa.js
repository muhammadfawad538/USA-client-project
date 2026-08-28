$(document).ready(function () {
    const SoftToast = Swal.mixin({
        toast: true,
        position: 'top-end',
        showConfirmButton: false,
        timer: 3000,
        timerProgressBar: true,
        showClass: { popup: 'animate__animated animate__fadeInDown animate__faster' },
        hideClass: { popup: 'animate__animated animate__fadeOutUp animate__faster' },
        customClass: { popup: 'modern-soft-toast' }
    });

    $("#g2g2faForm").validate({
        rules: {
            one_time_password: { required: true, digits: true, minlength: 6, maxlength: 6 }
        },
        messages: {
            one_time_password: {
                required: "Please enter the 6-digit OTP code.",
                digits: "Only numbers are allowed.",
                minlength: "OTP must be exactly 6 digits.",
                maxlength: "OTP must be exactly 6 digits."
            }
        },
        highlight: function (element) {
            $(element).closest('.input-group-container').addClass('error-border');
        },
        unhighlight: function (element) {
            $(element).closest('.input-group-container').removeClass('error-border');
        },
        errorPlacement: function (error, element) {
            error.insertAfter(element.closest('.input-group-container'));
        },
        submitHandler: function (formForm) {
            const btn = $('#submitBtn');
            const origText = btn.find('.btn-text').html();

            btn.addClass('btn-loading').prop('disabled', true);
            btn.find('.btn-text').html(
                '<i class="bi bi-arrow-repeat animate__animated animate__spin d-inline-block me-2"></i> Verifying OTP Token...'
            );

            $.ajax({
                url: $(formForm).attr('action'),
                method: 'POST',
                data: $(formForm).serialize(),
                dataType: 'json',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                success: function (response) {
                    if (response.success) {
                        SoftToast.fire({
                            icon: 'success',
                            iconColor: '#10b981',
                            title: '2FA Verification Passed',
                            html: 'Token authorized. Booting secure console workspace...'
                        });
                        setTimeout(function () {
                            window.location.href = response.redirect;
                        }, 2500);
                    }
                },
                error: function (xhr) {
                    btn.removeClass('btn-loading').prop('disabled', false);
                    btn.find('.btn-text').html(origText);

                    let errorMsg = "Verification failed. Please check the token.";

                    if (xhr.status === 422 && xhr.responseJSON && xhr.responseJSON.message) {
                        errorMsg = xhr.responseJSON.message;
                    } else if (xhr.responseJSON && xhr.responseJSON.error) {
                        errorMsg = xhr.responseJSON.error;
                    }

                    SoftToast.fire({
                        icon: 'error',
                        iconColor: '#ef4444',
                        title: 'Verification Failed',
                        html: errorMsg
                    });
                }
            });
        }
    });
});