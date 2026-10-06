@extends('storefront.layout')
@section('title', __('Sign in — DigVault'))

@section('content')
    <section class="dv-container dv-section dv-narrow">
        <h1 class="dv-page-title">{{ __('Sign in') }}</h1>

        @if ($errors->any())
            <div class="dv-region-warning" role="alert">
                <p>{{ $errors->first() }}</p>
            </div>
        @endif

        <form method="POST" action="{{ route('shop.login') }}" class="dv-form">
            @csrf
            <label for="email">{{ __('Email') }}</label>
            <input id="email" type="email" name="email" value="{{ old('email') }}" required autocomplete="email">

            <label for="password">{{ __('Password') }}</label>
            <input id="password" type="password" name="password" required autocomplete="current-password">

            <label class="dv-form-check">
                <input type="checkbox" name="remember" value="1"> {{ __('Keep me signed in') }}
            </label>

            <button type="submit" class="dv-form-submit">{{ __('Sign in') }}</button>
        </form>

        <p class="dv-form-alt">
            <a class="dv-detail-link" href="{{ route('shop.password.forgot') }}">{{ __('Forgot your password?') }}</a>
        </p>

        <p class="dv-form-alt">
            {{ __('No account yet?') }} <a class="dv-detail-link" href="{{ route('shop.register') }}">{{ __('Create one') }}</a>.
        </p>
    </section>
@endsection
