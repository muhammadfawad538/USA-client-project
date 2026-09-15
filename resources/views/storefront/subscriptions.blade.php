@extends('storefront.layout')
@section('title', __('Vault Subscriptions — DigVault'))

@section('content')
    <section class="dv-container dv-section">
        <h1 class="dv-page-title">{{ __('Vault Subscriptions') }}</h1>
        <p class="dv-page-note">
            {{ __('A flat discount on your basket, store credit every period, extra DV Gold, and priority support on the higher tiers.') }}
        </p>

        @if ($active)
            <div class="dv-account-card mt-3">
                <p>
                    {{ __('You are on :tier.', ['tier' => $tiers[$active->tier]['name'] ?? ucfirst($active->tier)]) }}
                    <a class="dv-detail-link" href="{{ route('shop.account.subscription') }}">{{ __('Manage your subscription') }}</a>.
                </p>
            </div>
        @endif

        <div class="dv-tier-grid">
            @foreach ($tiers as $key => $tier)
                <div class="dv-tier-card @if ($active?->tier === $key) dv-tier-card-active @endif">
                    <h2 class="dv-tier-name">{{ $tier['name'] }}</h2>
                    <p class="dv-tier-price">
                        {{ number_format($tier['price_amount'], 2) }} {{ config('subscriptions.currency') }}
                        <span class="dv-tier-price-period">{{ __('/ month') }}</span>
                    </p>

                    <ul class="dv-tier-features">
                        <li>
                            {{ __(':percent% off up to :max non-discounted items every order', [
                                'percent' => $tier['discount_percent'],
                                'max'     => $tier['discount_max_items'],
                            ]) }}
                        </li>
                        <li>
                            {{ __(':multiplier&times; DV Gold points', ['multiplier' => rtrim(rtrim(number_format($tier['points_multiplier'], 1), '0'), '.')]) }}
                        </li>
                        @if ($tier['signup_credit_amount'] > 0)
                            <li>
                                {{ __(':amount :currency store credit on signup (expires in :months months)', [
                                    'amount'   => number_format($tier['signup_credit_amount'], 2),
                                    'currency' => config('subscriptions.currency'),
                                    'months'   => $tier['credit_expiry_months'],
                                ]) }}
                            </li>
                        @endif
                        @if ($tier['monthly_credit_amount'] > 0)
                            <li>
                                {{ __(':amount :currency store credit every month (expires in :months months)', [
                                    'amount'   => number_format($tier['monthly_credit_amount'], 2),
                                    'currency' => config('subscriptions.currency'),
                                    'months'   => $tier['credit_expiry_months'],
                                ]) }}
                            </li>
                        @endif
                        @if ($tier['claimable_gift_card_amount'] > 0)
                            <li>
                                {{ __('Claim a :amount :currency DV Gift Card (expires in :months months)', [
                                    'amount'   => number_format($tier['claimable_gift_card_amount'], 2),
                                    'currency' => config('subscriptions.currency'),
                                    'months'   => $tier['gift_card_expiry_months'],
                                ]) }}
                            </li>
                        @endif
                        @if ($tier['priority_support'])
                            <li>{{ __('Priority support ticket status') }}</li>
                        @endif
                    </ul>

                    @auth('customer')
                        @if (! $active)
                            <form method="POST" action="{{ route('shop.subscriptions.subscribe', $key) }}">
                                @csrf
                                <button type="submit" class="dv-form-submit">{{ __('Subscribe to :tier', ['tier' => $tier['name']]) }}</button>
                            </form>
                        @elseif ($active->tier === $key)
                            <p class="dv-badge dv-badge-on">{{ __('Your current tier') }}</p>
                        @else
                            <p class="dv-page-note">{{ __('Cancel your current subscription first to switch tiers.') }}</p>
                        @endif
                    @else
                        <a class="dv-form-submit" href="{{ route('shop.login') }}">{{ __('Sign in to subscribe') }}</a>
                    @endauth
                </div>
            @endforeach
        </div>
    </section>
@endsection
