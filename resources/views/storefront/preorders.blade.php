@extends('storefront.layout')
@section('title', __('Pre-orders — DigVault'))

@section('content')
    <section class="dv-container dv-section">
        <h1 class="dv-page-title">{{ __('Coming soon') }}</h1>
        <p class="dv-page-note">
            {{ __('Reserve a title before it launches and the price you see today is the price you pay. We deliver it the day it releases.') }}
        </p>

        @auth('customer')
            @if ($preorders->isNotEmpty())
                <h2 class="dv-section-title">{{ __('Your reservations') }}</h2>
                <div class="dv-basket">
                    @foreach ($preorders as $preorder)
                        <div class="dv-basket-line dv-ticket-line">
                            <span class="dv-basket-name">
                                {{ $preorder->product?->name ?? __('Removed title') }}
                                <small class="dv-card-region">
                                    {{ $preorder->reference }} &middot; {{ $preorder->statusLabel() }}
                                    @if ($preorder->product?->release_date)
                                        &middot; {{ __('releases :date', ['date' => $preorder->product->release_date->format('j M Y')]) }}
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
                                    <button class="dv-basket-remove">{{ __('Cancel') }}</button>
                                </form>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif
        @endauth

        <h2 class="dv-section-title">{{ __('Upcoming titles') }}</h2>

        @if ($products->isEmpty())
            <p class="dv-empty">
                {{ $activeRegion
                    ? __('Nothing announced for worldwide release or :region yet.', ['region' => $activeRegion])
                    : __('Nothing announced for worldwide release yet.') }}
            </p>
        @else
            <div class="dv-product-grid">
                @foreach ($products as $product)
                    <div class="dv-preorder-card">
                        @include('storefront.partials.product-card')

                        <p class="dv-preorder-date">
                            @if ($product->release_date)
                                {{ __('Releases :date', ['date' => $product->release_date->format('j M Y')]) }}
                            @else
                                {{ __('Release date to be confirmed') }}
                            @endif
                        </p>

                        @auth('customer')
                            <form method="POST" action="{{ route('shop.preorders.reserve', $product->slug) }}">
                                @csrf
                                <button class="dv-form-submit">{{ __('Reserve') }}</button>
                            </form>
                        @else
                            <a class="dv-detail-link" href="{{ route('shop.login') }}">{{ __('Sign in to reserve') }}</a>
                        @endauth
                    </div>
                @endforeach
            </div>

            <div class="dv-pagination">{{ $products->links() }}</div>
        @endif
    </section>
@endsection
