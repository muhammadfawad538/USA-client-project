@extends('storefront.layout')
@section('title', __('Vault picker — DigVault'))

@section('content')
    <section class="dv-container dv-section">
        <h1 class="dv-page-title">{{ __('Vault picker') }}</h1>
        <p class="dv-page-note">
            {{ __('Looking for something specific? Browse :count items and narrow it down.', ['count' => number_format($total)]) }}
        </p>

        <form method="GET" action="{{ route('shop.picker') }}" class="dv-picker">
            <input type="search" name="q" value="{{ $filters['q'] ?? '' }}"
                placeholder="{{ __('Title, brand or publisher') }}" aria-label="{{ __('Search the vault') }}">

            <select name="category" aria-label="{{ __('Category') }}">
                <option value="">{{ __('Any category') }}</option>
                @foreach ($navCategories as $key => $definition)
                    <option value="{{ $key }}" @selected(($filters['category'] ?? '') === $key)>
                        {{ __($definition['label']) }}
                    </option>
                @endforeach
            </select>

            {{-- Same Platform/Price facets as the home page's Vault Finder banner —
                 see ProductTagger — so a choice made there lands here pre-selected
                 rather than resetting to "Any platform". --}}
            <select name="tag_platform" aria-label="{{ __('Platform') }}">
                <option value="">{{ __('Any platform') }}</option>
                @foreach ($vaultFinder['platforms'] as $tag => $option)
                    @continue($option['count'] === 0 && ($filters['tag_platform'] ?? '') !== $tag)
                    <option value="{{ $tag }}" @selected(($filters['tag_platform'] ?? '') === $tag)>
                        {{ $option['label'] }} ({{ number_format($option['count']) }})
                    </option>
                @endforeach
            </select>

            <select name="price_range" aria-label="{{ __('Price') }}">
                <option value="">{{ __('Any price') }}</option>
                @foreach ($vaultFinder['price_ranges'] as $band => $option)
                    @continue($option['count'] === 0 && ($filters['price_range'] ?? '') !== $band)
                    <option value="{{ $band }}" @selected(($filters['price_range'] ?? '') === $band)>
                        {{ $option['label'] }} ({{ number_format($option['count']) }})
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
                <a class="dv-filter-clear" href="{{ route('shop.picker') }}">
                    <span aria-hidden="true">&times;</span> {{ __('Clear filters') }}
                </a>
            @endif
        </form>

        {{-- Active filter chips: each one is the current filter set minus that one
             key, so removing "Platform" keeps whatever else is applied rather than
             clearing the search back to nothing. --}}
        @if (array_filter($filters))
            <div class="dv-filter-chips">
                @foreach ($filters as $key => $value)
                    @continue(blank($value))

                    @php
                        $label = match ($key) {
                            'q'            => __('Search: :value', ['value' => $value]),
                            'category'     => __('Category: :value', ['value' => $navCategories[$value]['label'] ?? $value]),
                            'tag_platform' => __('Platform: :value', ['value' => $vaultFinder['platforms'][$value]['label'] ?? $value]),
                            'price_range'  => __('Price: :value', ['value' => $vaultFinder['price_ranges'][$value]['label'] ?? $value]),
                            'region'       => __('Region: :value', ['value' => $shopRegions[$value] ?? $value]),
                            default        => "{$key}: {$value}",
                        };
                    @endphp
                    <a class="dv-filter-chip" href="{{ route('shop.picker', array_diff_key($filters, [$key => null])) }}">
                        {{ $label }} <span aria-hidden="true">&times;</span>
                    </a>
                @endforeach
            </div>
        @endif

        @if ($products->isEmpty())
            <p class="dv-empty">
                {{ __('Nothing matched.') }}
                @unless ($activeRegion)
                    {{ __('Some products only appear once you have chosen your country above.') }}
                @endunless
            </p>
        @else
            <p class="dv-result-count">{{ __(':count items', ['count' => number_format($products->total())]) }}</p>

            <div class="dv-product-grid">
                @foreach ($products as $product)
                    @include('storefront.partials.product-card')
                @endforeach
            </div>

            <div class="dv-pagination">{{ $products->links() }}</div>
        @endif
    </section>
@endsection
