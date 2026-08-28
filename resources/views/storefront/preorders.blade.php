@extends('storefront.layout')
@section('title', 'Pre-orders — DigVault')

@section('content')
    <section class="dv-container dv-section">
        <h1 class="dv-page-title">Coming soon</h1>
        <p class="dv-page-note">
            Reserve a title before it launches and the price you see today is the price
            you pay. We deliver it the day it releases.
        </p>

        @auth('customer')
            @if ($preorders->isNotEmpty())
                <h2 class="dv-section-title">Your reservations</h2>
                <div class="dv-basket">
                    @foreach ($preorders as $preorder)
                        <div class="dv-basket-line dv-ticket-line">
                            <span class="dv-basket-name">
                                {{ $preorder->product?->name ?? 'Removed title' }}
                                <small class="dv-card-region">
                                    {{ $preorder->reference }} &middot; {{ $preorder->statusLabel() }}
                                    @if ($preorder->product?->release_date)
                                        &middot; releases {{ $preorder->product->release_date->format('j M Y') }}
                                    @endif
                                </small>
                            </span>
                            <span class="dv-basket-price">
                                {{ number_format($preorder->total(), 2) }} {{ $preorder->currency }}
                            </span>
                            @if (in_array($preorder->status, ['reserved', 'ready']))
                                <form method="POST" action="{{ route('shop.preorders.cancel', $preorder->reference) }}">
                                    @csrf
                                    @method('DELETE')
                                    <button class="dv-basket-remove">Cancel</button>
                                </form>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif
        @endauth

        <h2 class="dv-section-title">Upcoming titles</h2>

        @if ($products->isEmpty())
            <p class="dv-empty">
                Nothing announced for
                {{ $activeRegion ? 'worldwide release or '.$activeRegion : 'worldwide release' }} yet.
            </p>
        @else
            <div class="dv-product-grid">
                @foreach ($products as $product)
                    <div class="dv-preorder-card">
                        @include('storefront.partials.product-card')

                        <p class="dv-preorder-date">
                            @if ($product->release_date)
                                Releases {{ $product->release_date->format('j M Y') }}
                            @else
                                Release date to be confirmed
                            @endif
                        </p>

                        @auth('customer')
                            <form method="POST" action="{{ route('shop.preorders.reserve', $product->slug) }}">
                                @csrf
                                <button class="dv-form-submit">Reserve</button>
                            </form>
                        @else
                            <a class="dv-detail-link" href="{{ route('shop.login') }}">Sign in to reserve</a>
                        @endauth
                    </div>
                @endforeach
            </div>

            <div class="dv-pagination">{{ $products->links() }}</div>
        @endif
    </section>
@endsection
