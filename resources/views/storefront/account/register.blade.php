@extends('storefront.layout')
@section('title', 'Create an account — DigVault')

@section('content')
    <section class="dv-container dv-section dv-narrow">
        <h1 class="dv-page-title">Create an account</h1>

        @if ($errors->any())
            <div class="dv-region-warning" role="alert">
                @foreach ($errors->all() as $error)
                    <p>{{ $error }}</p>
                @endforeach
            </div>
        @endif

        <form method="POST" action="{{ route('shop.register') }}" class="dv-form">
            @csrf
            <label for="name">Name</label>
            <input id="name" type="text" name="name" value="{{ old('name') }}" required autocomplete="name">

            <label for="email">Email</label>
            <input id="email" type="email" name="email" value="{{ old('email') }}" required autocomplete="email">

            <label for="password">Password</label>
            <input id="password" type="password" name="password" required autocomplete="new-password">
            <small class="dv-form-hint">At least 10 characters.</small>

            <label for="password_confirmation">Confirm password</label>
            <input id="password_confirmation" type="password" name="password_confirmation" required
                autocomplete="new-password">

            <button type="submit" class="dv-form-submit">Create account</button>
        </form>

        <p class="dv-form-alt">
            Already have one? <a class="dv-detail-link" href="{{ route('shop.login') }}">Sign in</a>.
        </p>
    </section>
@endsection
