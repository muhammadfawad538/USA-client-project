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
            <ul class="dv-recovery-codes">
                @foreach (session('recovery_codes_once') as $code)
                    <li>{{ $code }}</li>
                @endforeach
            </ul>
        @endif

        <a href="{{ route('shop.account') }}" class="dv-form-submit dv-form-submit-link">{{ __("I've saved these") }}</a>
    </section>
@endsection
