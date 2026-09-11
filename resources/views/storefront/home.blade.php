@extends('storefront.layout')
@section('title', __('DigVault — One Vault. Everything Digital.'))

@section('content')
    <section class="dv-hero">
        <div class="dv-container dv-hero-inner">
            @include('storefront.partials.hero-vault')

            <div class="dv-hero-copy">
                {{-- Two lines by design, kept as its own pair of keys rather than
                     splitting the shared "One Vault. Everything Digital." string
                     — that one is also used verbatim in the footer tagline and
                     the error-page mark, both single-line, and must not change. --}}
                <h1 class="dv-hero-title">{{ __('One Vault.') }}<br>{{ __('Everything Digital.') }}</h1>
                <p class="dv-hero-text">
                    {{ __('Game keys, gaming top-ups, gift cards and software licences. Delivered instantly, priced without the nonsense.') }}
                </p>
                {{-- Reuses .dv-vault-banner-cta's pill styling rather than a
                     second copy of the same button CSS. --}}
                <a href="{{ route('shop.picker') }}" class="dv-vault-banner-cta">
                    {{ __('Start Shopping') }}
                    <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.4"
                        stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M5 12h14" /><path d="m13 6 6 6-6 6" />
                    </svg>
                </a>
            </div>

            {{-- Real cover art from the vault itself, not stock imagery — see
                 CatalogueController::heroMedia(). Skipped entirely rather than
                 shown empty when there is nothing to put in it. Each tile is a
                 real link (not aria-hidden decoration) straight through to the
                 product or campaign page it pictures. --}}
            @if (!empty($heroMedia))
                <div class="dv-hero-media">
                    @foreach ($heroMedia as $item)
                        <a href="{{ $item['url'] }}" class="dv-hero-media-tile" title="{{ $item['title'] }}">
                            <img src="{{ $item['image'] }}" alt="{{ $item['title'] }}" loading="eager" decoding="async"
                                onerror="this.closest('.dv-hero-media-tile').remove()">
                        </a>
                    @endforeach
                </div>
            @endif
        </div>
    </section>

    @include('storefront.partials.vault-banner')

    <section class="dv-container dv-section">
        <h2 class="dv-section-title">{{ __('Browse the vault') }}</h2>

        <div class="dv-category-grid">
            {{-- A category with nothing anywhere is not a category, it is a gap in the
                 data. Showing "Other, 0 products" as something to browse invites a
                 click on an empty page. --}}
            @foreach ($categories as $key => $definition)
                @continue(($anywhere[$key] ?? 0) === 0)

                <a href="{{ route('shop.category', $key) }}" class="dv-category-tile">
                    <span class="dv-category-name">{{ __($definition['label']) }}</span>
                    <span class="dv-category-count">
                        @if (($counts[$key] ?? 0) > 0)
                            {{ trans_choice(':count product|:count products', $counts[$key], ['count' => number_format($counts[$key])]) }}
                        @else
                            {{-- There is stock, it is just all country-locked. Saying
                                 "0 products" here reads as a broken shop. --}}
                            {{ __(':count available by country', ['count' => number_format($anywhere[$key])]) }}
                        @endif
                    </span>
                </a>
            @endforeach
        </div>
    </section>

    {{-- One preview row per primary category rather than one mixed "in the vault
         right now" grid, so a shopper sees what each shelf actually holds before
         clicking through. A category with nothing to show for this visitor right
         now (all region-locked elsewhere, say) simply has no section here. --}}
    @foreach ($previews as $key => $products)
        @continue($products->isEmpty())

        <section class="dv-container dv-section">
            <div class="dv-section-head">
                <h2 class="dv-section-title">
                    {{ __(':category in the vault', ['category' => __($categories[$key]['label'])]) }}
                </h2>
                <a href="{{ route('shop.category', $key) }}" class="dv-view-all">{{ __('View all') }}</a>
            </div>

            <div class="dv-product-grid">
                @foreach ($products as $product)
                    @include('storefront.partials.product-card')
                @endforeach
            </div>
        </section>
    @endforeach

    {{-- The Vault Finder banner: a shortcut into the picker for a shopper who
         thinks in "a Steam gift card under $10" rather than a category name.
         Platform tags come from ProductTagger, not the supplier's own
         `platform` column, which most products never send — see that class
         for why. Placed last, directly above the footer, so it reads as the
         page's closing "still haven't found it?" prompt rather than
         competing with the category shelves above. --}}
    <section class="dv-container dv-section">
        <div class="dv-vault-finder">
            <div class="dv-vault-finder-glow" aria-hidden="true"></div>

            <div class="dv-vault-finder-head">
                <h2 class="dv-vault-finder-title">{{ __('Vault Finder') }}</h2>
                <p class="dv-vault-finder-note">{{ __('Discover games, gift cards, and top-ups tailored to your platform, budget, or region.') }}</p>
            </div>

            <form method="GET" action="{{ route('shop.picker') }}" class="dv-vault-finder-form">
                <label class="dv-vault-finder-field">
                    <span class="dv-vault-finder-label">{{ __('Search') }}</span>
                    <input type="search" name="q" placeholder="{{ __('Title, brand or publisher') }}" aria-label="{{ __('Search the vault') }}">
                </label>

                <label class="dv-vault-finder-field">
                    <span class="dv-vault-finder-label">{{ __('Platform') }}</span>
                    <select name="tag_platform" aria-label="{{ __('Platform') }}">
                        <option value="">{{ __('Any platform') }}</option>
                        @foreach ($vaultFinder['platforms'] as $tag => $option)
                            @continue($option['count'] === 0)
                            <option value="{{ $tag }}">{{ $option['label'] }} ({{ number_format($option['count']) }})</option>
                        @endforeach
                    </select>
                </label>

                <label class="dv-vault-finder-field">
                    <span class="dv-vault-finder-label">{{ __('Price range') }}</span>
                    <select name="price_range" aria-label="{{ __('Price') }}">
                        <option value="">{{ __('Any price') }}</option>
                        @foreach ($vaultFinder['price_ranges'] as $band => $option)
                            @continue($option['count'] === 0)
                            <option value="{{ $band }}">{{ $option['label'] }} ({{ number_format($option['count']) }})</option>
                        @endforeach
                    </select>
                </label>

                <label class="dv-vault-finder-field">
                    <span class="dv-vault-finder-label">{{ __('Region') }}</span>
                    <select name="region" aria-label="{{ __('Region') }}">
                        <option value="">{{ __('Any region') }}</option>
                        @foreach ($shopRegions as $code => $name)
                            <option value="{{ $code }}">{{ $name }}</option>
                        @endforeach
                    </select>
                </label>

                <button type="submit" class="dv-vault-finder-submit">{{ __('Find it') }}</button>
            </form>
        </div>
    </section>

    @include('storefront.partials.partners-ticker')
@endsection
