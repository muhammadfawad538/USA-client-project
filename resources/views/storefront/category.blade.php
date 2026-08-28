@extends('storefront.layout')
@section('title', $definition['label'].' — DigVault')

@section('content')
    {{-- The gift card banner, on the card shelves only. The client asked for a
         second moving banner highlighting popular gift card brands, and it would be
         noise on a page of game keys. --}}
    @if (in_array($category, [\App\Services\Catalog\StoreCategory::GIFT_CARDS, \App\Services\Catalog\StoreCategory::GAMING_GIFT_CARDS], true))
        @include('storefront.partials.banner', [
            'banners' => \App\Models\StoreBanner::running()
                ->for(\App\Models\StoreBanner::PLACEMENT_GIFT_CARDS)->limit(6)->get(),
            'bannerLabel' => 'Popular gift cards',
        ])
    @endif

    <section class="dv-container dv-section">
        <h1 class="dv-page-title">{{ $definition['label'] }}</h1>

        {{-- The category's own rule, said out loud. A shopper wondering why they cannot
             see a region-locked key deserves the reason rather than an empty grid. --}}
        <p class="dv-page-note">{{ $definition['rule'] }}</p>

        @if ($products->isEmpty())
            {{-- Named, not coded. "Nothing here yet for DE" is the same abbreviation
                 the client asked us to stop showing. --}}
            @include('storefront.partials.nothing-found', [
                'title' => $activeRegion
                    ? 'Nothing here for '.\App\Services\Catalog\Regions::name($activeRegion).' yet'
                    : 'Nothing here that ships worldwide',
                'body' => $activeRegion
                    ? 'This category has no stock for that country at the moment. Other categories may still have plenty.'
                    : 'Nearly everything in this category is sold country by country. Choose your country above and it will fill up.',
            ])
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
