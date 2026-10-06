@extends('storefront.layout')
@section('title', __('Save your recovery codes — DigVault'))

@section('content')
    <section class="dv-container dv-section dv-narrow">
        <h1 class="dv-page-title">{{ __('Save your recovery codes') }}</h1>
        <p class="dv-form-alt">
            {{ __('Store these somewhere safe. Each code signs you in once if you ever lose access to your email, then it stops working. They will not be shown again.') }}
        </p>

        @if (session('recovery_codes_once', []) === [])
            {{-- Reached directly rather than right after verifying — the codes
                 were already shown and cleared from the session, so there is
                 nothing left to display here. --}}
            <div class="dv-region-warning" role="alert">
                <p>{{ __('These codes have already been shown once and cannot be displayed again.') }}</p>
            </div>
        @else
            <ul class="dv-recovery-codes" id="dv-recovery-codes-list">
                @foreach (session('recovery_codes_once') as $code)
                    <li>{{ $code }}</li>
                @endforeach
            </ul>

            <p>
                <button type="button" id="dv-copy-codes-btn" class="dv-detail-link dv-resend-btn">{{ __('Copy to clipboard') }}</button>
                &middot;
                <button type="button" id="dv-download-codes-btn" class="dv-detail-link dv-resend-btn">{{ __('Download codes') }}</button>
            </p>
        @endif

        <a href="{{ route('shop.account') }}" class="dv-form-submit dv-form-submit-link">{{ __("I've saved these") }}</a>
    </section>

    @if (session('recovery_codes_once', []) !== [])
        <script>
            (function () {
                var codes = @json(session('recovery_codes_once'));
                var copyBtn = document.getElementById('dv-copy-codes-btn');
                var downloadBtn = document.getElementById('dv-download-codes-btn');
                var copyLabel = copyBtn.textContent;

                copyBtn.addEventListener('click', function () {
                    navigator.clipboard.writeText(codes.join('\n')).then(function () {
                        copyBtn.textContent = @json(__('Copied!'));
                        setTimeout(function () { copyBtn.textContent = copyLabel; }, 2000);
                    });
                });

                downloadBtn.addEventListener('click', function () {
                    var blob = new Blob([codes.join('\n') + '\n'], {type: 'text/plain'});
                    var url = URL.createObjectURL(blob);
                    var link = document.createElement('a');
                    link.href = url;
                    link.download = 'digvault-recovery-codes.txt';
                    document.body.appendChild(link);
                    link.click();
                    document.body.removeChild(link);
                    URL.revokeObjectURL(url);
                });
            })();
        </script>
    @endif
@endsection
