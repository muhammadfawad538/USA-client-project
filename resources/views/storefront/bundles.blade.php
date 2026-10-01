@extends('storefront.layout')
@section('title', __('Bundles — DigVault'))

@section('content')
    <section class="dv-container dv-section">
        <h1 class="dv-page-title">{{ __('Bundles') }}</h1>
        <p class="dv-page-note">
            {{ __('A handful of products, packaged together at one price.') }}
        </p>

        @if ($bundles->isEmpty())
            <p class="dv-empty">{{ __('No bundles are running right now.') }}</p>
        @else
            <div class="dv-tier-grid">
                @foreach ($bundles as $bundle)
                    <div class="dv-tier-card">
                        <h2 class="dv-tier-name">{{ $bundle->name }}</h2>

                        @if ($bundle->description)
                            <p class="dv-page-note">{{ $bundle->description }}</p>
                        @endif

                        <p class="dv-tier-price">
                            {{ number_format($bundle->price_amount, 2) }} {{ $bundle->currency }}
                        </p>

                        <ul class="dv-tier-features">
                            @foreach ($bundle->items as $item)
                                <li>
                                    {{ $item->quantity > 1 ? $item->quantity.'x ' : '' }}{{ $item->product?->name ?? __('Removed product') }}
                                </li>
                            @endforeach
                        </ul>

                        @if ($bundle->ends_at)
                            <p class="dv-form-alt">{{ __('Ends :date', ['date' => $bundle->ends_at->format('j M Y')]) }}</p>
                        @endif

                        @if ($bundle->items->count() === 3)
                            <form method="POST" action="{{ route('shop.basket.add-bundle', $bundle) }}">
                                @csrf
                                <button type="submit" class="dv-form-submit">{{ __('Add bundle to basket') }}</button>
                            </form>
                        @endif
                    </div>
                @endforeach
            </div>
        @endif
    </section>
@endsection
