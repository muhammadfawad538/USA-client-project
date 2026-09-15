@extends('storefront.layout')
@section('title', __('DV Gift Cards — DigVault'))

@section('content')
    <section class="dv-container dv-section dv-narrow">
        <h1 class="dv-page-title">{{ __('DV Gift Cards') }}</h1>
        <p class="dv-page-note">
            {{ __('Spendable on anything in the vault. Check what is left on a card, and use the balance towards your next order.') }}
        </p>

        <h2 class="dv-section-title">{{ __('Check a balance') }}</h2>

        <form method="POST" action="{{ route('shop.gift-cards.check') }}" class="dv-form">
            @csrf
            <label for="code">{{ __('Card code') }}</label>
            <input id="code" type="text" name="code" placeholder="DV-XXXX-XXXX-XXXX-XXXX"
                autocomplete="off" required maxlength="40">
            <button type="submit" class="dv-form-submit">{{ __('Check balance') }}</button>
        </form>

        @if ($result)
            <div class="dv-account-card mt-3">
                <p>{{ $result['message'] }}</p>
            </div>
        @endif

        @auth('customer')
            <p class="dv-page-note">
                <a class="dv-detail-link" href="{{ route('shop.gift-cards.purchase') }}">{{ __('Buy a gift card for a friend or family member') }}</a>
            </p>

            <h2 class="dv-section-title">{{ __('Add a card to your account') }}</h2>
            <p class="dv-page-note">
                {{ __('Once a card is on your account you will not need the code again.') }}
            </p>

            <form method="POST" action="{{ route('shop.gift-cards.claim') }}" class="dv-form">
                @csrf
                <label for="claim-code">{{ __('Card code') }}</label>
                <input id="claim-code" type="text" name="code" autocomplete="off" required maxlength="40">
                <button type="submit" class="dv-form-submit">{{ __('Add to my account') }}</button>
            </form>

            @if ($cards->isNotEmpty())
                <h2 class="dv-section-title">{{ __('Your cards') }}</h2>
                <div class="dv-basket">
                    @foreach ($cards as $card)
                        <div class="dv-basket-line dv-ticket-line">
                            <span class="dv-basket-name">
                                {{ $card->maskedCode() }}
                                <small class="dv-card-region">
                                    @if ($card->hasExpired())
                                        {{ __('Expired :date', ['date' => $card->expires_at->format('j M Y')]) }}
                                    @elseif ($card->expires_at)
                                        {{ __('Valid until :date', ['date' => $card->expires_at->format('j M Y')]) }}
                                    @else
                                        {{ __('No expiry') }}
                                    @endif
                                </small>
                            </span>
                            <span class="dv-basket-price">
                                {{ number_format((float) $card->balance, 2) }} {{ $card->currency }}
                            </span>
                        </div>
                    @endforeach
                </div>
            @endif
        @else
            <p class="dv-empty">
                <a class="dv-detail-link" href="{{ route('shop.login') }}">{{ __('Sign in') }}</a>
                {{ __('to keep a card on your account so you do not need the code again.') }}
            </p>
        @endauth
    </section>
@endsection
