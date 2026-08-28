@extends('storefront.layout')
@section('title', $definition['label'].' — DigVault')

@section('content')
    <section class="dv-container dv-section">
        <h1 class="dv-page-title">{{ $definition['label'] }}</h1>

        {{-- The category's own rule, said out loud. A shopper wondering why they cannot
             see a region-locked key deserves the reason rather than an empty grid. --}}
        <p class="dv-page-note">{{ $definition['rule'] }}</p>

        @if ($products->isEmpty())
            {{-- Named, not coded. "Nothing here yet for DE" is the same abbreviation
                 the client asked us to stop showing. --}}
            <p class="dv-empty">
                Nothing here yet for
                {{ $activeRegion
                    ? 'worldwide products or '.\App\Services\Catalog\Regions::name($activeRegion)
                    : 'worldwide delivery' }}.
                @unless ($activeRegion)
                    Nearly everything in this category is sold country by country. Choose
                    your country above to see it.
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
