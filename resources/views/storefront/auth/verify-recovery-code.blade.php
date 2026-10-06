@extends('storefront.layout')
@section('title', __('Use a recovery code — DigVault'))

@section('content')
    <section class="dv-container dv-section dv-narrow">
        <h1 class="dv-page-title">{{ __('Use a recovery code') }}</h1>
        <p class="dv-form-alt">{{ __('Enter one of the 8-character backup codes you saved when you set up your account. Each one works only once.') }}</p>

        @if ($errors->any())
            <div class="dv-region-warning" role="alert">
                <p>{{ $errors->first() }}</p>
            </div>
        @endif

        <form method="POST" action="{{ route('shop.2fa.recovery') }}" class="dv-form">
            @csrf
            <label for="code">{{ __('Recovery code') }}</label>
            <input id="code" class="dv-otp-input" type="text" name="code" maxlength="8" autocomplete="off"
                autocapitalize="characters" autofocus required>

            <button type="submit" class="dv-form-submit">{{ __('Verify') }}</button>
        </form>

        <p class="dv-form-alt">
            {{ __('Have your email instead?') }}
            <a class="dv-detail-link" href="{{ route('shop.2fa.verify') }}">{{ __('Enter the emailed code') }}</a>.
        </p>
    </section>
@endsection
