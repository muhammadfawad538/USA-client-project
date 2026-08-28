@extends('storefront.layout')
@section('title', 'DV Gift Cards — DigVault')

@section('content')
    <section class="dv-container dv-section dv-narrow">
        <h1 class="dv-page-title">DV Gift Cards</h1>
        <p class="dv-page-note">
            Spendable on anything in the vault. Check what is left on a card, and use
            the balance towards your next order.
        </p>

        <h2 class="dv-section-title">Check a balance</h2>

        <form method="POST" action="{{ route('shop.gift-cards.check') }}" class="dv-form">
            @csrf
            <label for="code">Card code</label>
            <input id="code" type="text" name="code" placeholder="DV-XXXX-XXXX-XXXX-XXXX"
                autocomplete="off" required maxlength="40">
            <button type="submit" class="dv-form-submit">Check balance</button>
        </form>

        @if ($result)
            <div class="dv-account-card mt-3">
                <p>{{ $result['message'] }}</p>
            </div>
        @endif

        @auth('customer')
            <h2 class="dv-section-title">Add a card to your account</h2>
            <p class="dv-page-note">
                Once a card is on your account you will not need the code again.
            </p>

            <form method="POST" action="{{ route('shop.gift-cards.claim') }}" class="dv-form">
                @csrf
                <label for="claim-code">Card code</label>
                <input id="claim-code" type="text" name="code" autocomplete="off" required maxlength="40">
                <button type="submit" class="dv-form-submit">Add to my account</button>
            </form>

            @if ($cards->isNotEmpty())
                <h2 class="dv-section-title">Your cards</h2>
                <div class="dv-basket">
                    @foreach ($cards as $card)
                        <div class="dv-basket-line dv-ticket-line">
                            <span class="dv-basket-name">
                                {{ $card->maskedCode() }}
                                <small class="dv-card-region">
                                    @if ($card->hasExpired())
                                        Expired {{ $card->expires_at->format('j M Y') }}
                                    @elseif ($card->expires_at)
                                        Valid until {{ $card->expires_at->format('j M Y') }}
                                    @else
                                        No expiry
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
                <a class="dv-detail-link" href="{{ route('shop.login') }}">Sign in</a>
                to keep a card on your account so you do not need the code again.
            </p>
        @endauth
    </section>
@endsection
