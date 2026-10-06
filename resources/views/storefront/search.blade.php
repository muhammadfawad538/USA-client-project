@extends('storefront.layout')
@section('title', __('Search — DigVault'))

@section('content')
    <section class="dv-container dv-section">
        <h1 class="dv-page-title">
            @if ($term !== '')
                {{ __('Results for ":term"', ['term' => $term]) }}
            @else
                {{ __('Search') }}
            @endif
        </h1>

        @if ($term === '')
            @include('storefront.partials.nothing-found', [
                'title' => __('Search the vault'),
                'body'  => __('Type a game, a brand or a platform into the box above and we will look through everything we carry.'),
            ])
        @elseif ($products->isEmpty())
            @include('storefront.partials.nothing-found', [
                'title' => __('Nothing matched that'),
                'body'  => $activeRegion
                    ? __('We could not find ":term" in the vault. Try fewer words, or a different spelling.', ['term' => $term])
                    : __('We could not find ":term". Some products only appear once you have chosen your country above.', ['term' => $term]),
            ])
        @elseif ($products->isEmpty())
            <p class="dv-empty">
                {{ __('Nothing matched ":term".', ['term' => $term]) }}
                @unless ($activeRegion)
                    {{ __('Some products only appear once you have chosen your country above.') }}
                @endunless
            </p>
        @else
            <p class="dv-result-count">{{ trans_choice(':count product|:count products', $products->total(), ['count' => number_format($products->total())]) }}</p>

            <div class="dv-product-grid">
                @foreach ($products as $product)
                    @include('storefront.partials.product-card')
                @endforeach
            </div>

            <div class="dv-pagination">{{ $products->links() }}</div>
        @endif
    </section>
@endsection
