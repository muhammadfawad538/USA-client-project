@extends('storefront.layout')
@section('title', __('Create an account — DigVault'))

@section('content')
    <section class="dv-container dv-section dv-narrow">
        <h1 class="dv-page-title">{{ __('Create an account') }}</h1>

        @if ($errors->any())
            <div class="dv-region-warning" role="alert">
                @foreach ($errors->all() as $error)
                    <p>{{ $error }}</p>
                @endforeach
            </div>
        @endif

        <form method="POST" action="{{ route('shop.register') }}" class="dv-form">
            @csrf
            <label for="name">{{ __('Name') }}</label>
            <input id="name" type="text" name="name" value="{{ old('name') }}" required autocomplete="name">

            <label for="email">{{ __('Email') }}</label>
            <input id="email" type="email" name="email" value="{{ old('email') }}" required autocomplete="email">

            <label for="password">{{ __('Password') }}</label>
            <input id="password" type="password" name="password" required autocomplete="new-password">
            <small class="dv-form-hint">{{ __('At least 10 characters.') }}</small>

            <label for="password_confirmation">{{ __('Confirm password') }}</label>
            <input id="password_confirmation" type="password" name="password_confirmation" required
                autocomplete="new-password">

            <button type="submit" class="dv-form-submit">{{ __('Create account') }}</button>
        </form>

        <p class="dv-form-alt">
            {{ __('Already have one?') }} <a class="dv-detail-link" href="{{ route('shop.login') }}">{{ __('Sign in') }}</a>.
        </p>
    </section>
@endsection
