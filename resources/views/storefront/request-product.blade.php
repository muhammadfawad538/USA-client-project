@extends('storefront.layout')
@section('title', __('Request a product — DigVault'))
@section('description', __('Cannot find what you are after? Tell us and we will try to get it into the vault.'))

@section('content')
    <section class="dv-container dv-section dv-narrow">
        <h1 class="dv-page-title">{{ __('Cannot find it?') }}</h1>
        <p class="dv-page-note">
            {{ __('Tell us what you are after and we will see whether we can get it into the vault. We carry tens of thousands of products and add more every week, so there is a decent chance we can.') }}
        </p>

        {{-- Confirmation, shown after the redirect rather than on the post, so a
             refresh cannot submit the same request twice. --}}
        @if (session('requested'))
            <div class="dv-form-notice dv-form-notice-good" role="status">
                <strong>{{ __('Thank you, that is noted.') }}</strong>
                {{ __('We have written down ":request" and someone will look at whether we can source it.', ['request' => session('requested')]) }}
            </div>
        @endif

        @if ($errors->any())
            <div class="dv-form-notice dv-form-notice-bad" role="alert">
                {{ $errors->first() }}
            </div>
        @endif

        <form method="POST" action="{{ route('shop.request-product.store') }}" class="dv-form">
            @csrf

            <label for="product">{{ __('What are you looking for?') }}</label>
            <input type="text" id="product" name="product" value="{{ old('product') }}"
                placeholder="{{ __('A game, a gift card brand, a top-up') }}" required maxlength="180">

            <div class="dv-form-row">
                <div>
                    <label for="platform">{{ __('Platform, if it matters') }}</label>
                    <input type="text" id="platform" name="platform" value="{{ old('platform') }}"
                        placeholder="Steam, Xbox, PlayStation" maxlength="60">
                </div>
                <div>
                    <label for="region">{{ __('Country you would redeem it in') }}</label>
                    <input type="text" id="region" name="region" value="{{ old('region') }}"
                        placeholder="{{ __('United Kingdom') }}" maxlength="60">
                </div>
            </div>

            <label for="notes">{{ __('Anything else worth knowing') }}</label>
            <textarea id="notes" name="notes" rows="3" maxlength="1000"
                placeholder="{{ __('An edition, an amount, or how soon you need it') }}">{{ old('notes') }}</textarea>

            <label for="email">{{ __('Your email, only if you want telling when it arrives') }}</label>
            <input type="email" id="email" name="email" value="{{ old('email') }}"
                placeholder="{{ __('Optional') }}" maxlength="180">

            <p class="dv-form-hint">
                {{ __('We only use an address to tell you about this one product. Leave it blank and the request still counts.') }}
            </p>

            <button type="submit" class="dv-button">{{ __('Send the request') }}</button>
        </form>
    </section>
@endsection
