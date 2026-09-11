@extends('storefront.layout')
@section('title', __('Reset password — DigVault'))

@section('content')
    <section class="dv-container dv-section dv-narrow">
        <h1 class="dv-page-title">{{ __('Choose a new password') }}</h1>

        @if ($errors->any())
            <div class="dv-region-warning" role="alert">
                <p>{{ $errors->first() }}</p>
            </div>
        @endif

        <form method="POST" action="{{ route('shop.password.reset') }}" class="dv-form">
            @csrf
            <label for="password">{{ __('New password') }}</label>
            <input id="password" type="password" name="password" required autocomplete="new-password" autofocus>
            <small class="dv-form-hint">{{ __('At least 10 characters.') }}</small>

            <label for="password_confirmation">{{ __('Confirm new password') }}</label>
            <input id="password_confirmation" type="password" name="password_confirmation" required autocomplete="new-password">

            <button type="submit" class="dv-form-submit">{{ __('Reset password') }}</button>
        </form>
    </section>
@endsection
