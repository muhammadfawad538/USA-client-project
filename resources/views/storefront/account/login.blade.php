@extends('storefront.layout')
@section('title', 'Sign in — DigVault')

@section('content')
    <section class="dv-container dv-section dv-narrow">
        <h1 class="dv-page-title">Sign in</h1>

        @if ($errors->any())
            <div class="dv-region-warning" role="alert">
                <p>{{ $errors->first() }}</p>
            </div>
        @endif

        <form method="POST" action="{{ route('shop.login') }}" class="dv-form">
            @csrf
            <label for="email">Email</label>
            <input id="email" type="email" name="email" value="{{ old('email') }}" required autocomplete="email">

            <label for="password">Password</label>
            <input id="password" type="password" name="password" required autocomplete="current-password">

            <label class="dv-form-check">
                <input type="checkbox" name="remember" value="1"> Keep me signed in
            </label>

            <button type="submit" class="dv-form-submit">Sign in</button>
        </form>

        <p class="dv-form-alt">
            No account yet? <a class="dv-detail-link" href="{{ route('shop.register') }}">Create one</a>.
        </p>
    </section>
@endsection
