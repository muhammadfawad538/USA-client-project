@extends('storefront.layout')
@section('title', __('Your subscription — DigVault'))

@section('content')
    <section class="dv-container dv-section dv-narrow">
        <h1 class="dv-page-title">{{ __('Your subscription') }}</h1>

        @if ($claimedGiftCard)
            <div class="dv-region-warning" role="alert">
                <p class="dv-region-warning-title">{{ __('Your gift card code — save this now') }}</p>
                <p>
                    {{ __('This code will not be shown again.') }}
                    <strong>{{ $claimedGiftCard['code'] }}</strong>
                    ({{ number_format($claimedGiftCard['amount'], 2) }} {{ $claimedGiftCard['currency'] }})
                </p>
            </div>
        @endif

        @if ($subscription)
            <div class="dv-account-card">
                <p><b>{{ __('Tier') }}</b> {{ $tiers[$subscription->tier]['name'] ?? ucfirst($subscription->tier) }}</p>
                <p><b>{{ __('Status') }}</b> {{ __(ucfirst($subscription->status)) }}</p>
                <p>
                    <b>{{ __('Current period') }}</b>
                    {{ $subscription->current_period_starts_at->format('j M Y') }}
                    &ndash;
                    {{ $subscription->current_period_ends_at?->format('j M Y') ?? __('ongoing') }}
                </p>
            </div>

            <h2 class="dv-section-title">{{ __('Your perks') }}</h2>
            <div class="dv-basket">
                <div class="dv-basket-line dv-ticket-line">
                    <span class="dv-basket-name">{{ __('Basket discount') }}</span>
                    <span class="dv-basket-price">{{ __(':percent% on up to :max items', ['percent' => $perks['discount_percent'], 'max' => $perks['discount_max_items']]) }}</span>
                </div>
                <div class="dv-basket-line dv-ticket-line">
                    <span class="dv-basket-name">{{ __('DV Gold multiplier') }}</span>
                    <span class="dv-basket-price">{{ rtrim(rtrim(number_format($perks['points_multiplier'], 1), '0'), '.') }}&times;</span>
                </div>
                <div class="dv-basket-line dv-ticket-line">
                    <span class="dv-basket-name">{{ __('Store credit balance') }}</span>
                    <span class="dv-basket-price">{{ number_format($storeCreditBalance, 2) }} {{ $retailCurrency }}</span>
                </div>
                <div class="dv-basket-line dv-ticket-line">
                    <span class="dv-basket-name">{{ __('Priority support') }}</span>
                    <span class="dv-basket-price">{{ $perks['priority_support'] ? __('Yes') : __('No') }}</span>
                </div>
            </div>

            @if (($tiers[$subscription->tier]['claimable_gift_card_amount'] ?? 0) > 0)
                <form method="POST" action="{{ route('shop.account.subscription.claim-gift-card', $subscription) }}" class="mt-3" id="giftCardClaimForm">
                    @csrf
                    <p>
                        <label><input type="radio" name="claim_mode" value="self" checked onchange="document.getElementById('giftCardRecipientFields').hidden = true"> {{ __('Keep gift card for myself') }}</label>
                        <label><input type="radio" name="claim_mode" value="send" onchange="document.getElementById('giftCardRecipientFields').hidden = false"> {{ __('Send gift card to someone') }}</label>
                    </p>
                    <div id="giftCardRecipientFields" hidden>
                        <input type="text" name="recipient_name" maxlength="255" placeholder="{{ __('Recipient name') }}">
                        <input type="email" name="recipient_email" maxlength="255" placeholder="{{ __('Recipient email') }}">
                        <textarea name="gift_message" maxlength="1000" placeholder="{{ __('Message (optional)') }}"></textarea>
                    </div>
                    <button type="submit" class="dv-form-submit" onclick="if (document.querySelector('[name=claim_mode]:checked').value === 'self') { document.querySelectorAll('#giftCardRecipientFields input, #giftCardRecipientFields textarea').forEach(f => f.value = ''); }">
                        {{ __('Claim your :amount :currency DV Gift Card', [
                            'amount'   => number_format($tiers[$subscription->tier]['claimable_gift_card_amount'], 2),
                            'currency' => config('subscriptions.currency'),
                        ]) }}
                    </button>
                </form>
                <p class="dv-form-alt">{{ __('This can only be claimed once per subscription.') }}</p>
            @endif

            <form method="POST" action="{{ route('shop.account.subscription.cancel', $subscription) }}" class="mt-3"
                onsubmit="return confirm({{ json_encode(__('Cancel your subscription? Perks stop immediately; any credit or points already earned stay on your account.')) }});">
                @csrf
                <button type="submit" class="dv-form-submit">{{ __('Cancel subscription') }}</button>
            </form>
        @else
            <p class="dv-empty">
                {{ __('You do not have an active subscription.') }}
                <a class="dv-detail-link" href="{{ route('shop.subscriptions') }}">{{ __('See the Vault tiers') }}</a>.
            </p>

            @if ($storeCreditBalance > 0)
                <div class="dv-account-card">
                    <p><b>{{ __('Store credit balance') }}</b> {{ number_format($storeCreditBalance, 2) }} {{ $retailCurrency }}</p>
                </div>
            @endif
        @endif
    </section>
@endsection
