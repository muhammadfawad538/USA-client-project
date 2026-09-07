@extends('storefront.layout')
@section('title', __('Budget picks — DigVault'))
@section('description', __('The cheapest keys, cards and top-ups in the vault, cheapest first.'))

@section('content')
    <section class="dv-container dv-section">
        <h1 class="dv-page-title">{{ __('Stretch it further') }}</h1>
        <p class="dv-page-note">
            {{ __('Everything in the vault, cheapest first. Set a ceiling and we will only show what comes in under it.') }}
        </p>

        {{-- Price ceilings. The amounts are in the shop's own currency, and the check
             below makes sure nothing shown breaks the promise in the heading. --}}
        <div class="dv-bands" role="group" aria-label="{{ __('Price ceiling') }}">
            <a href="{{ route('shop.budget', array_filter(['category' => $category])) }}"
                class="dv-band {{ $under ? '' : 'is-on' }}">{{ __('Any price') }}</a>

            @foreach ($bands as $band)
                <a href="{{ route('shop.budget', array_filter(['under' => $band, 'category' => $category])) }}"
                    class="dv-band {{ (string) $under === (string) $band ? 'is-on' : '' }}">
                    {{ __('Under :amount', ['amount' => $band]) }}
                </a>
            @endforeach
        </div>

        <div class="dv-bands dv-bands-quiet" role="group" aria-label="{{ __('Category') }}">
            <a href="{{ route('shop.budget', array_filter(['under' => $under])) }}"
                class="dv-band {{ $category ? '' : 'is-on' }}">{{ __('Everything') }}</a>

            @foreach ($navCategories as $key => $definition)
                @continue(($counts[$key] ?? 0) === 0)
                <a href="{{ route('shop.budget', array_filter(['under' => $under, 'category' => $key])) }}"
                    class="dv-band {{ $category === $key ? 'is-on' : '' }}">{{ __($definition['label']) }}</a>
            @endforeach
        </div>

        @php
            /*
             * A last guard, not the filter. The query already divides the highest
             * markup out of the ceiling so what arrives here is within it; this only
             * catches a product whose own rule somehow prices it higher, rather than
             * letting a page headed "under 5" show something at six.
             */
            $shown = $products->filter(function ($product) use ($priceFormatter, $activeCurrency, $under) {
                if (! $under) {
                    return true;
                }

                $price = $priceFormatter->forDisplay($product, $activeCurrency);

                return $price['amount'] !== null && $price['amount'] <= (float) $under;
            });
        @endphp

        @if ($shown->isEmpty())
            @include('storefront.partials.nothing-found', [
                'title' => $under ? __('Nothing under :amount here yet', ['amount' => $under]) : __('Nothing to show yet'),
                'body'  => $under
                    ? __('Try lifting the ceiling a little, or a different category. Prices move as suppliers restock.')
                    : __('Choose your country above and the shelves will fill up.'),
            ])
        @else
            <p class="dv-result-count">
                {{ __(':count shown, cheapest first', ['count' => $shown->count()]) }}
            </p>

            <div class="dv-product-grid">
                @foreach ($shown as $product)
                    @include('storefront.partials.product-card')
                @endforeach
            </div>

            <div class="dv-pagination">{{ $products->links() }}</div>
        @endif
    </section>
@endsection
