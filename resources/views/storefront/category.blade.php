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
            'bannerLabel' => __('Popular gift cards'),
        ])
    @endif

    <section class="dv-container dv-section">
        <h1 class="dv-page-title">{{ __($definition['label']) }}</h1>

        {{-- The category's own rule, said out loud. A shopper wondering why they cannot
             see a region-locked key deserves the reason rather than an empty grid. --}}
        <p class="dv-page-note">{{ __($definition['rule']) }}</p>

        {{-- Same toolbar as the picker, scoped to this category: filters stack rather
             than replace each other, and the category itself never leaves the URL. --}}
        <form method="GET" action="{{ route('shop.category', $category) }}" class="dv-picker">
            <input type="search" name="q" value="{{ $filters['q'] ?? '' }}"
                placeholder="{{ __('Title, brand or publisher') }}" aria-label="{{ __('Search this category') }}">

            @if (!empty($platforms))
                <select name="platform" aria-label="{{ __('Platform') }}">
                    <option value="">{{ __('Any platform') }}</option>
                    @foreach ($platforms as $platform)
                        <option value="{{ $platform }}" @selected(($filters['platform'] ?? '') === $platform)>
                            {{ $platform }}
                        </option>
                    @endforeach
                </select>
            @endif

            <select name="under" aria-label="{{ __('Price') }}">
                <option value="">{{ __('Any price') }}</option>
                @foreach ([5, 10, 20, 50] as $band)
                    <option value="{{ $band }}" @selected((string) ($filters['under'] ?? '') === (string) $band)>
                        {{ __('Under :amount', ['amount' => $band]) }}
                    </option>
                @endforeach
            </select>

            {{-- Full country names, as the client asked. An abbreviation in a filter is
                 a guess the shopper has to make. --}}
            <select name="region" aria-label="{{ __('Region') }}">
                <option value="">{{ __('Any region') }}</option>
                @foreach ($shopRegions as $code => $name)
                    <option value="{{ $code }}" @selected(($filters['region'] ?? '') === $code)>{{ $name }}</option>
                @endforeach
            </select>

            <button type="submit">{{ __('Find it') }}</button>

            @if (array_filter($filters))
                <a class="dv-filter-clear" href="{{ route('shop.category', $category) }}">
                    <span aria-hidden="true">&times;</span> {{ __('Clear filters') }}
                </a>
            @endif
        </form>

        @if ($products->isEmpty())
            {{-- Named, not coded. "Nothing here yet for DE" is the same abbreviation
                 the client asked us to stop showing. --}}
            @include('storefront.partials.nothing-found', [
                'title' => $activeRegion
                    ? __('Nothing here for :region yet', ['region' => \App\Services\Catalog\Regions::name($activeRegion)])
                    : __('Nothing here that ships worldwide'),
                'body' => $activeRegion
                    ? __('This category has no stock for that country at the moment. Other categories may still have plenty.')
                    : __('Nearly everything in this category is sold country by country. Choose your country above and it will fill up.'),
            ])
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
