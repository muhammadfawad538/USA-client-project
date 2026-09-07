@extends('storefront.layout')
@section('title', __('Your vault — DigVault'))

@section('content')
    <section class="dv-container dv-section">
        <h1 class="dv-page-title">{{ __('Your vault') }}</h1>

        {{-- A basket outlives the page it was filled from. Rather than removing lines
             quietly, anything that can no longer be bought is named, so a shopper is
             not surprised at checkout by something vanishing. --}}
        @if (!empty($problems))
            <div class="dv-region-warning" role="alert">
                <p class="dv-region-warning-title">{{ __('Some items need your attention') }}</p>
                @foreach ($problems as $problem)
                    <p>{{ $problem['item']->product?->name ?? __('An item') }} — {{ $problem['reason'] }}</p>
                @endforeach
            </div>
        @endif

        @if ($cart->items->isEmpty())
            <p class="dv-empty">
                {{ __('Nothing in your vault yet.') }}
                <a class="dv-detail-link" href="{{ route('shop.home') }}">{{ __('Start browsing') }}</a>.
            </p>
        @else
            <div class="dv-basket">
                @foreach ($cart->items as $item)
                    <div class="dv-basket-line">
                        <span class="dv-basket-media">
                            @if ($item->product?->image_url)
                                <img src="{{ $item->product->image_url }}" alt="" loading="lazy" onerror="this.remove()">
                            @endif
                        </span>

                        <span class="dv-basket-name">
                            {{ $item->product?->name ?? __('Removed product') }}
                            @if ($item->product?->region_code && !\App\Services\Catalog\Regions::isWorldwide($item->product->region_code))
                                <small class="dv-badge dv-badge-region">{{ \App\Services\Catalog\Regions::restrictionLabel($item->product->region_code) }}</small>
                            @endif
                        </span>

                        <form action="{{ route('shop.basket.update', $item->id) }}" method="POST" class="dv-basket-qty">
                            @csrf
                            <label class="visually-hidden" for="qty-{{ $item->id }}">{{ __('Quantity') }}</label>
                            <input id="qty-{{ $item->id }}" type="number" name="quantity" value="{{ $item->quantity }}"
                                min="0" max="20" onchange="this.form.submit()">
                        </form>

                        <span class="dv-basket-price">
                            {{ number_format($item->lineTotal(), 2) }} {{ $item->currency }}
                        </span>

                        <form action="{{ route('shop.basket.remove', $item->id) }}" method="POST">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="dv-basket-remove" aria-label="{{ __('Remove') }}">{{ __('Remove') }}</button>
                        </form>
                    </div>
                @endforeach
            </div>

            <div class="dv-basket-total">
                @if ($cart->total() !== null)
                    <span>{{ __('Total') }}</span>
                    <strong>{{ number_format($cart->total(), 2) }} {{ $cart->currency() }}</strong>
                @else
                    {{-- Two currencies in one basket have no single total, and converting
                         at a rate we may not hold is the last thing to invent on a number
                         someone is about to pay. --}}
                    <span>{{ __('Your vault holds more than one currency, so there is no single total yet.') }}</span>
                @endif
            </div>

            <p class="dv-buybox-soon">{{ __('Checkout opens soon.') }}</p>
        @endif
    </section>
@endsection
