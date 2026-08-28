<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>DigVault | Sign In</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/animate.css/4.1.1/animate.min.css" />
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@100;200;300;400;500;600;700;800;900&display=swap"
        rel="stylesheet">
    <link rel="stylesheet" href="{{ asset('css/login.css') }}">
    <link rel="icon" type="image/png" href="{{ asset('images/favicon-96x96.png') }}" sizes="96x96" />
</head>

<body>
    <div class="w-100 h-100 d-flex flex-column flex-lg-row">
        <div class="col-lg-6 left-panel d-flex align-items-center justify-content-center">
            <div class="text-center p-4">
                <img src="{{ asset('images/logo.jpeg') }}" alt="Logo" class="img-fluid"
                    style="max-width: 80%; height: auto; border-radius: 12px;">
            </div>
        </div>

        <div class="col-lg-6 right-panel">
            <div class="login-form-box">
                <h1 class="form-title">Sign in to Admin Panel</h1>
                <p class="form-subtitle">Manage your scrapers, webhooks, and secure API integration keys.</p>

                @if (session('error'))
                    <div class="alert alert-danger d-flex align-items-center mb-3" role="alert">
                        <i class="bi bi-exclamation-triangle-fill me-2"></i>
                        <div>{{ session('error') }}</div>
                    </div>
                @endif

                <form method="POST" action="{{ route('admin.login') }}" id="g2gLoginForm">
                    @csrf

                    <div class="mb-3 position-relative">
                        <label class="form-label-title">Email Address</label>
                        <div class="input-group-container @error('email') is-invalid @enderror">
                            <i class="bi bi-envelope"></i>
                            <input type="email" name="email" id="email" value="{{ old('email') }}"
                                placeholder="Enter Your Email" autocomplete="off">
                        </div>
                        @error('email')
                            <div class="text-danger small mt-1 custom-error-msg">{{ $message }}</div>
                        @enderror
                    </div>

                    <div class="mb-3 position-relative">
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <label class="form-label-title m-0">Password</label>
                        </div>
                        <div
                            class="input-group-container @error('password') is-invalid @enderror d-flex align-items-center justify-content-between">
                            <div class="d-flex align-items-center flex-grow-1">
                                <i class="bi bi-key"></i>
                                <input type="password" name="password" id="password" placeholder="Enter Your Password"
                                    autocomplete="current-password" class="w-100">
                            </div>
                            <i class="bi bi-eye-slash text-muted me-1 password-toggle" style="cursor:pointer;"
                                id="togglePassword"></i>
                        </div>
                        @error('password')
                            <div class="text-danger small mt-1 custom-error-msg">{{ $message }}</div>
                        @enderror
                    </div>

                    <div class="mb-4 d-flex align-items-center gap-2">
                        <input type="checkbox" name="remember" id="keepSession" class="form-check-input-custom"
                            {{ old('remember') ? 'checked' : '' }}>
                        <label for="keepSession" class="form-check-label-custom">Keep session authorized for 30
                            days</label>
                    </div>

                    <button type="submit" id="submitBtn" class="btn-g2g-submit mb-4"
                        style="transition: all 0.4s ease;">
                        <span class="btn-text">Open Console Dashboard <i class="bi bi-arrow-right ms-2"></i></span>
                    </button>
                </form>
            </div>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/jquery-validation@1.19.5/dist/jquery.validate.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script src="{{ asset('js/login.js') }}"></script>
</body>

</html>
