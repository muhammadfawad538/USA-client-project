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
            <p class="dv-empty">Type something into the search box to look through the vault.</p>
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
