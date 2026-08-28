<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>DigVault | 2FA Verification</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/animate.css/4.1.1/animate.min.css" />
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{{ asset('css/login.css') }}">
    <link rel="icon" type="image/png" href="{{ asset('images/favicon-96x96.png') }}" sizes="96x96" />
    <style>
        body {
            font-family: 'Inter', sans-serif;
            background-color: #f8fafc;
            color: #1e293b;
            overflow-x: hidden;
        }

        .right-panel {
            background: #ffffff;
            display: flex;
            align-items: center;
            justify-content: center;
            min-height: 100vh;
            padding: 2rem;
            border-left: 1px solid #e2e8f0;
        }

        .modern-white-card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 24px;
            padding: 3rem 2.5rem;
            width: 100%;
            max-width: 460px;
            box-shadow: 0 10px 25px rgba(0, 0, 0, 0.03);
        }

        .glow-icon {
            width: 64px;
            height: 64px;
            background: linear-gradient(135deg, #400b64, #7c1fbb);
            border-radius: 16px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            box-shadow: 0 8px 16px rgba(79, 70, 229, 0.15);
            margin-bottom: 1.5rem;
        }

        .modern-title {
            font-size: 1.75rem;
            font-weight: 700;
            color: #0f172a;
            margin-bottom: 0.5rem;
        }

        .modern-subtitle {
            color: #64748b;
            font-size: 0.925rem;
            line-height: 1.5;
            margin-bottom: 2rem;
        }

        .custom-input-group {
            background: #f1f5f9;
            border: 1px solid #cbd5e1;
            border-radius: 14px;
            padding: 0.75rem 1rem;
            display: flex;
            align-items: center;
            transition: all 0.3s ease;
        }

        .custom-input-group:focus-within {
            border-color: #400b64;
            box-shadow: 0 0 0 3px rgba(79, 70, 229, 0.1);
            background: #ffffff;
        }

        .custom-input-group i {
            color: #400b64;
            font-size: 1.25rem;
        }

        .modern-otp-input {
            background: transparent;
            border: none;
            color: #0f172a;
            font-size: 1.5rem;
            font-weight: 700;
            letter-spacing: 10px;
            text-align: center;
            width: 100%;
        }

        .modern-otp-input:focus {
            outline: none;
        }

        .btn-modern-submit {
            background: linear-gradient(135deg, #400b64, rgb(93, 81, 219));
            color: #ffffff;
            border: none;
            border-radius: 14px;
            padding: 0.85rem;
            width: 100%;
            font-weight: 600;
            font-size: 0.95rem;
            letter-spacing: 0.5px;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 0.5rem;
            transition: all 0.3s ease;
            box-shadow: 0 4px 12px rgba(79, 70, 229, 0.2);
            cursor: pointer;
        }

        .btn-modern-submit:hover {
            transform: translateY(-2px);
            box-shadow: 0 6px 20px rgba(79, 70, 229, 0.3);
        }

        .error-border {
            border-color: #ef4444 !important;
            box-shadow: 0 0 0 3px rgba(239, 68, 68, 0.1) !important;
        }

        .input-group-container {
            display: contents;
            align-items: center;
            border: 1px solid #e2e8f0;
            border-radius: 22px;
            padding: 10px 14px;
            margin-bottom: 0.3rem;
            background-color: #fff;
        }
    </style>
</head>

<body>
    <div class="w-100 h-100 d-flex flex-column flex-lg-row" style="min-height: 100vh;">
        <div class="col-lg-6 left-panel d-flex align-items-center justify-content-center"
            style="background-color: #0b0f19;">
            <div class="text-center p-4">
                <img src="{{ asset('images/logo.jpeg') }}" alt="Logo"
                    class="img-fluid animate__animated animate__fadeIn"
                    style="max-width: 80%; height: auto; border-radius: 20px; box-shadow: 0 25px 50px -12px rgba(0,0,0,0.5);">
            </div>
        </div>

        <div class="col-lg-6 right-panel">
            <div class="modern-white-card text-center animate__animated animate__fadeInUp">
                <div class="glow-icon">
                    <i class="bi bi-shield-lock-fill text-white fs-3"></i>
                </div>
                <h1 class="modern-title">2FA Verification</h1>
                <p class="modern-subtitle">Security checkpoint. Please enter the 6-digit dynamic token generated inside
                    your Google Authenticator app.</p>

                <form method="POST" action="{{ route('admin.2fa.verify') }}" id="g2g2faForm">
                    @csrf

                    <div class="mb-4 text-start">
                        <label class="form-label-title text-uppercase mb-2"
                            style="font-size: 0.75rem; letter-spacing: 1.5px; color: #64748b; font-weight: 600;">Secure
                            Auth Token</label>
                        <div class="input-group-container">
                            <div class="custom-input-group">
                                <i class="bi bi-patch-check-fill ms-2"></i>
                                <input type="text" name="one_time_password" id="one_time_password"
                                    placeholder="000000" maxlength="6" required autocomplete="off" autofocus
                                    class="modern-otp-input">
                            </div>
                        </div>
                    </div>

                    <button type="submit" id="submitBtn" class="btn-modern-submit">
                        <span class="btn-text">Authorize & Enter Dashboard <i
                                class="bi bi-chevron-right ms-1"></i></span>
                    </button>
                </form>
                <div class="text-center mt-3">
                    <form action="{{ route('admin.2fa.cancel') }}" method="POST" style="display: inline;">
                        @csrf
                        <button type="submit" class="btn btn-link text-muted text-decoration-none text-sm">
                            <i class="bi bi-arrow-left"></i> Use a different email / Back to login
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/jquery-validation@1.19.5/dist/jquery.validate.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script src="{{ asset('js/2fa.js') }}"></script>
</body>

</html>
