@extends('storefront.layout')
@section('title', __('Your account — DigVault'))

@section('content')
    <section class="dv-container dv-section dv-narrow">
        <h1 class="dv-page-title">{{ __('Hello, :name', ['name' => $customer->name]) }}</h1>

        <div class="dv-account-card">
            <p><b>{{ __('Email') }}</b> {{ $customer->email }}</p>
            <p><b>{{ __('Shopping from') }}</b> {{ $customer->region ?: __('Worldwide products only') }}</p>
            <p><b>{{ __('Prices in') }}</b> {{ $customer->currency ?: $retailCurrency }}</p>
            <p><b>{{ __('In your vault') }}</b> {{ trans_choice(':count item|:count items', $cart->itemCount(), ['count' => $cart->itemCount()]) }}</p>
        </div>

        {{-- Orders, downloads and loyalty land here once checkout exists. Saying so
             beats an empty panel that looks like something failed to load. --}}
        <p class="dv-empty">
            {{ __('Your orders and delivered keys will appear here once checkout opens.') }}
        </p>

        <p>
            <a class="dv-detail-link" href="{{ route('shop.loyalty') }}">{{ __('DV Gold') }}</a>
            &middot;
            <a class="dv-detail-link" href="{{ route('shop.account.subscription') }}">{{ __('Subscription') }}</a>
            &middot;
            <a class="dv-detail-link" href="{{ route('shop.support') }}">{{ __('Support tickets') }}</a>
        </p>

        <div class="dv-account-card dv-security-card" id="security">
            <h2 class="dv-card-title">{{ __('Security & Two-Factor Authentication') }}</h2>

            <p>
                <b>{{ __('Status') }}</b>
                <span class="dv-badge dv-badge-on">{{ __('Enabled via Email OTP') }}</span>
                {{ __('— required for every DigVault account.') }}
            </p>

            <p>
                <b>{{ __('Backup recovery codes') }}</b>
                @if ($recoveryCodesTotal > 0)
                    {{ __(':remaining of :total unused', ['remaining' => $recoveryCodesRemaining, 'total' => $recoveryCodesTotal]) }}
                @else
                    {{ __('None generated yet') }}
                @endif
            </p>

            <p class="dv-form-alt">
                {{ __('Codes cannot be shown again once you leave this page, only replaced. Regenerating immediately invalidates every existing code.') }}
            </p>

            <form method="POST" action="{{ route('shop.account.recovery-codes.regenerate') }}"
                onsubmit="return confirm({{ json_encode(__('This invalidates all existing recovery codes and issues a new set. Continue?')) }});">
                @csrf
                <button type="submit" class="dv-form-submit">
                    {{ $recoveryCodesTotal > 0 ? __('Regenerate recovery codes') : __('Generate recovery codes') }}
                </button>
            </form>
        </div>

        <form method="POST" action="{{ route('shop.logout') }}">
            @csrf
            <button type="submit" class="dv-form-submit">{{ __('Sign out') }}</button>
        </form>
    </section>
@endsection
