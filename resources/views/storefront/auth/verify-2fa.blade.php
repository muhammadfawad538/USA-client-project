@extends('storefront.layout')
@section('title', __('Verify it\'s you — DigVault'))

@section('content')
    <section class="dv-container dv-section dv-narrow">
        <h1 class="dv-page-title">{{ __('Verify it\'s you') }}</h1>
        <p class="dv-form-alt">{{ __('Enter the 6-digit code we just emailed you. It expires in 10 minutes.') }}</p>

        @if ($errors->any())
            <div class="dv-region-warning" role="alert">
                <p>{{ $errors->first() }}</p>
            </div>
        @endif

        <form method="POST" action="{{ route('shop.2fa.verify') }}" class="dv-form">
            @csrf
            <label for="code">{{ __('Verification code') }}</label>
            <input id="code" class="dv-otp-input" type="text" name="code" inputmode="numeric" pattern="[0-9]*"
                maxlength="6" autocomplete="one-time-code" autofocus required>

            <button type="submit" class="dv-form-submit">{{ __('Verify') }}</button>
        </form>

        <form method="POST" action="{{ route('shop.2fa.resend') }}" id="dv-resend-form">
            @csrf
            <button type="submit" id="dv-resend-btn" class="dv-detail-link dv-resend-btn" @if ($resendIn > 0) disabled @endif>
                <span id="dv-resend-label">
                    @if ($resendIn > 0)
                        {{ __('Resend code in :s s', ['s' => $resendIn]) }}
                    @else
                        {{ __('Resend code') }}
                    @endif
                </span>
            </button>
        </form>

        <p class="dv-form-alt">
            {{ __('Lost access to your email?') }}
            <a class="dv-detail-link" href="{{ route('shop.2fa.recovery') }}">{{ __('Use a recovery code instead') }}</a>.
        </p>
    </section>

    <script>
        (function () {
            var remaining = {{ (int) $resendIn }};
            var btn = document.getElementById('dv-resend-btn');
            var label = document.getElementById('dv-resend-label');

            if (remaining <= 0) return;

            var resendText = @json(__('Resend code'));

            var timer = setInterval(function () {
                remaining -= 1;

                if (remaining <= 0) {
                    clearInterval(timer);
                    btn.removeAttribute('disabled');
                    label.textContent = resendText;
                    return;
                }

                label.textContent = @json(__('Resend code in')) + ' ' + remaining + @json(__(' s'));
            }, 1000);
        })();
    </script>
@endsection
