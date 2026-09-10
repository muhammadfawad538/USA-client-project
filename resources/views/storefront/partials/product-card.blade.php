{{--
    One product on a grid.

    The price comes from the pricing engine through StorefrontPrice, so a card and a
    product page can never disagree about what something costs. A product with no
    price is shown as unavailable rather than as free.
--}}
@php($cardPrice = $priceFormatter->forDisplay($product, $activeCurrency))
@php($cardName = $product->displayName())
@php($inStock = $product->hasLiveSupply())

<a href="{{ route('shop.product', $product->slug) }}" class="dv-card">
    {{-- Supplier CDN artwork, lazily loaded and never stretched. Products from
         suppliers that send no imagery fall back to a lettered tile rather than a
         broken image or an empty space. --}}
    <span class="dv-card-media">
        {{-- Always rendered, and covered by the image when there is one. Around 1% of
             supplier cover URLs 404, and a stored URL is not the same as a picture:
             without this the card showed a broken-image icon instead. --}}
        <span class="dv-card-fallback" aria-hidden="true">{{ strtoupper(mb_substr($cardName, 0, 1)) }}</span>

        {{-- card_image_url prefers a landscape image from the product's gallery
             (see ImageOrientation), falling back to the plain image_url when no
             landscape alternative exists — most products, since it's set only
             when the sync job actually found one. --}}
        @if ($product->card_image_url)
            <img src="{{ $product->card_image_url }}" alt="{{ $cardName }}" loading="lazy" decoding="async"
                onerror="this.remove()">
        @endif
    </span>

    <span class="dv-card-category">{{ __(\App\Services\Catalog\StoreCategory::label($product->store_category)) }}</span>

    <span class="dv-card-name">{{ $cardName }}</span>

    {{-- A badge rather than a line of text. The client asked for region locks to be
         unmistakable on the card itself, so the restriction is seen before the click
         rather than discovered at checkout. --}}
    @if (!\App\Services\Catalog\Regions::isWorldwide($product->region_code) && $product->region_code)
        <span class="dv-badge dv-badge-region">{{ \App\Services\Catalog\Regions::restrictionLabel($product->region_code) }}</span>
    @else
        <span class="dv-badge dv-badge-global">{{ __('Worldwide') }}</span>
    @endif

    @if ($product->platform)
        <span class="dv-card-platform">{{ $product->platform }}</span>
    @endif

    <span class="dv-card-price">
        @if (! $inStock || $cardPrice['amount'] === null)
            {{-- No live supplier offer, or nothing the pricing engine could work
                 a real price from. Said outright rather than left as blank space
                 next to a product that reads as ready to buy. --}}
            <span class="dv-badge dv-badge-outofstock">{{ $inStock ? __('Unavailable') : __('Out of stock') }}</span>
        @else
            {{ $priceFormatter->format($cardPrice) }}
            @if ($cardPrice['converted'])
                <small class="dv-card-approx">{{ __('approx.') }}</small>
            @endif
        @endif
    </span>
</a>
