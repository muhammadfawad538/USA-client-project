@extends('storefront.layout')
@section('title', __('Buy a DV Gift Card — DigVault'))

@section('content')
    <section class="dv-container dv-section dv-narrow">
        <h1 class="dv-page-title">{{ __('Buy a DV Gift Card') }}</h1>
        <p class="dv-page-note">
            {{ __('Pick an amount and send it straight to a friend or family member — they get the code by email, redeemable for anything on DigVault.') }}
        </p>

        <form method="POST" action="{{ route('shop.gift-cards.purchase') }}" class="dv-form" id="dv-gift-purchase-form">
            @csrf

            <label>{{ __('Amount') }}</label>
            <div class="dv-preset-amounts" role="group" aria-label="{{ __('Preset amounts') }}">
                @foreach ($presets as $preset)
                    <button type="button" class="dv-preset-amount" data-amount="{{ $preset }}">
                        {{ number_format($preset) }} {{ $activeCurrency }}
                    </button>
                @endforeach
            </div>

            <label for="amount">{{ __('Amount (:min–:max :currency)', ['min' => 5, 'max' => 500, 'currency' => $activeCurrency]) }}</label>
            <input id="amount" type="number" name="amount" step="0.01" min="5" max="500"
                value="{{ old('amount') }}" required>
            @error('amount') <p class="dv-form-error">{{ $message }}</p> @enderror

            <label for="recipient_name">{{ __("Recipient's name") }}</label>
            <input id="recipient_name" type="text" name="recipient_name" value="{{ old('recipient_name') }}" required maxlength="120">
            @error('recipient_name') <p class="dv-form-error">{{ $message }}</p> @enderror

            <label for="recipient_email">{{ __("Recipient's email") }}</label>
            <input id="recipient_email" type="email" name="recipient_email" value="{{ old('recipient_email') }}" required maxlength="191">
            @error('recipient_email') <p class="dv-form-error">{{ $message }}</p> @enderror

            <label for="message">{{ __('Personal message (optional)') }}</label>
            <textarea id="message" name="message" rows="3" maxlength="500">{{ old('message') }}</textarea>
            @error('message') <p class="dv-form-error">{{ $message }}</p> @enderror

            <button type="submit" class="dv-form-submit">{{ __('Send gift card') }}</button>
        </form>
    </section>

    <script>
        (function () {
            var buttons = document.querySelectorAll('.dv-preset-amount');
            var amount = document.getElementById('amount');

            buttons.forEach(function (button) {
                button.addEventListener('click', function () {
                    amount.value = button.dataset.amount;
                    buttons.forEach(function (b) { b.classList.remove('dv-preset-amount-active'); });
                    button.classList.add('dv-preset-amount-active');
                });
            });
        })();
    </script>
@endsection
