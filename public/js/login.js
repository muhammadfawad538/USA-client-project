$(document).ready(function () {
    $('#togglePassword').on('click', function () {
        const passwordInput = $('#password');

        if (passwordInput.attr('type') === 'password') {
            passwordInput.attr('type', 'text');
            $(this).removeClass('bi-eye-slash').addClass('bi-eye');
        } else {
            passwordInput.attr('type', 'password');
            $(this).removeClass('bi-eye').addClass('bi-eye-slash');
        }
    });

    const SoftToast = Swal.mixin({
        toast: true,
        position: 'top-end',
        showConfirmButton: false,
        timer: 3000,
        timerProgressBar: true,
        showClass: {
            popup: 'animate__animated animate__fadeInDown animate__faster'
        },
        hideClass: {
            popup: 'animate__animated animate__fadeOutUp animate__faster'
        },
        customClass: {
            popup: 'modern-soft-toast'
        }
    });

    $("#g2gLoginForm").validate({
        rules: {
            email: {
                required: true,
                email: true
            },
            password: {
                required: true,
                minlength: 6
            }
        },
        messages: {
            email: {
                required: "Please enter your registered email address.",
                email: "Please enter a valid email address."
            },
            password: {
                required: "Please provide your account security password.",
                minlength: "Password must be at least 6 characters."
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
                '<i class="bi bi-arrow-repeat animate__animated animate__spin d-inline-block me-2"></i> Verifying credentials...'
            );

            $.ajax({
                url: $(formForm).attr('action'),
                method: 'POST',
                data: $(formForm).serialize(),
                dataType: 'json',
                headers: {
                    'X-Requested-With': 'XMLHttpRequest'
                },
                success: function (response) {
                    if (response.success) {
                        SoftToast.fire({
                            icon: 'success',
                            iconColor: '#10b981',
                            title: 'Secure Access Granted',
                            html: 'Environment cleared. Opening your sync workspace...'
                        });
                        setTimeout(function () {
                            window.location.href = response.redirect;
                        }, 3000);
                    }
                },
                error: function (xhr) {
                    btn.removeClass('btn-loading').prop('disabled', false);
                    btn.find('.btn-text').html(origText);

                    let errorMsg = "Authentication failed. Please try again.";

                    if (xhr.status === 422 && xhr.responseJSON && xhr.responseJSON
                        .message) {
                        errorMsg = xhr.responseJSON
                            .message;
                    }

                    SoftToast.fire({
                        icon: 'error',
                        iconColor: '#ef4444',
                        title: 'Sign In Failed',
                        html: errorMsg
                    });
                }
            });
        }
    });
});