@extends('storefront.layout')
@section('title', 'Your account — DigVault')

@section('content')
    <section class="dv-container dv-section dv-narrow">
        <h1 class="dv-page-title">Hello, {{ $customer->name }}</h1>

        <div class="dv-account-card">
            <p><b>Email</b> {{ $customer->email }}</p>
            <p><b>Shopping from</b> {{ $customer->region ?: 'Worldwide products only' }}</p>
            <p><b>Prices in</b> {{ $customer->currency ?: $retailCurrency }}</p>
            <p><b>In your vault</b> {{ $cart->itemCount() }} item{{ $cart->itemCount() === 1 ? '' : 's' }}</p>
        </div>

        {{-- Orders, downloads and loyalty land here once checkout exists. Saying so
             beats an empty panel that looks like something failed to load. --}}
        <p class="dv-empty">
            Your orders and delivered keys will appear here once checkout opens.
        </p>

        <p>
            <a class="dv-detail-link" href="{{ route('shop.loyalty') }}">DV Gold</a>
            &middot;
            <a class="dv-detail-link" href="{{ route('shop.support') }}">Support tickets</a>
        </p>

        <form method="POST" action="{{ route('shop.logout') }}">
            @csrf
            <button type="submit" class="dv-form-submit">Sign out</button>
        </form>
    </section>
@endsection
