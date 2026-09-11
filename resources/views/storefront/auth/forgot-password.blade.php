@extends('storefront.layout')
@section('title', __('Forgot password — DigVault'))

@section('content')
    <section class="dv-container dv-section dv-narrow">
        <h1 class="dv-page-title">{{ __('Forgot your password?') }}</h1>
        <p class="dv-form-alt">{{ __('Enter your account email and we will send you a verification code.') }}</p>

        @if ($errors->any())
            <div class="dv-region-warning" role="alert">
                <p>{{ $errors->first() }}</p>
            </div>
        @endif

        <form method="POST" action="{{ route('shop.password.forgot') }}" class="dv-form">
            @csrf
            <label for="email">{{ __('Email') }}</label>
            <input id="email" type="email" name="email" value="{{ old('email') }}" required autocomplete="email" autofocus>

            <button type="submit" class="dv-form-submit">{{ __('Send code') }}</button>
        </form>

        <p class="dv-form-alt">
            <a class="dv-detail-link" href="{{ route('shop.login') }}">{{ __('Back to sign in') }}</a>
        </p>
    </section>
@endsection
