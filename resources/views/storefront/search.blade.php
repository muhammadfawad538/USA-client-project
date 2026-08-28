@extends('storefront.layout')
@section('title', 'Search — DigVault')

@section('content')
    <section class="dv-container dv-section">
        <h1 class="dv-page-title">
            @if ($term !== '')
                Results for "{{ $term }}"
            @else
                Search
            @endif
        </h1>

        @if ($term === '')
            @include('storefront.partials.nothing-found', [
                'title' => 'Search the vault',
                'body'  => 'Type a game, a brand or a platform into the box above and we will look through everything we carry.',
            ])
        @elseif ($products->isEmpty())
            @include('storefront.partials.nothing-found', [
                'title' => 'Nothing matched that',
                'body'  => $activeRegion
                    ? 'We could not find "'.$term.'" in the vault. Try fewer words, or a different spelling.'
                    : 'We could not find "'.$term.'". Some products only appear once you have chosen your country above.',
            ])
        @elseif ($products->isEmpty())
            <p class="dv-empty">
                Nothing matched "{{ $term }}".
                @unless ($activeRegion)
                    Some products only appear once you have chosen your country above.
                @endunless
            </p>
        @else
            <p class="dv-result-count">{{ number_format($products->total()) }} products</p>

            <div class="dv-product-grid">
                @foreach ($products as $product)
                    @include('storefront.partials.product-card')
                @endforeach
            </div>

            <div class="dv-pagination">{{ $products->links() }}</div>
        @endif
    </section>
@endsection
