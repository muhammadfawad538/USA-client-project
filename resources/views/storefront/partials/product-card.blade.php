{{--
    One product on a grid.

    The price comes from the pricing engine through StorefrontPrice, so a card and a
    product page can never disagree about what something costs. A product with no
    price is shown as unavailable rather than as free.
--}}
@php($cardPrice = $priceFormatter->forDisplay($product, $activeCurrency))
@php($cardName = $product->displayName())
@php($inStock = $product->hasLiveSupply())
{{--
    Game keys read as a poster (2:3, tall box art); every other storefront
    category (gaming/plain gift cards, payment cards, software) reads as a
    landscape card face (16:9) — the client's split.

    card_image_url prefers a landscape image from the product's gallery (see
    ImageOrientation), falling back to the plain image_url when no landscape
    alternative exists. That's exactly right for the landscape categories,
    but wrong for game keys: forcing a landscape override into a 2:3 poster
    frame would defeat the point of showing the actual (usually portrait)
    box art, so game keys read from image_url first instead.
--}}
@php($isPortrait = $product->store_category === \App\Services\Catalog\StoreCategory::GAME_KEYS)
@php($cardImage = $isPortrait ? ($product->image_url ?: $product->card_image_url) : $product->card_image_url)

<a href="{{ route('shop.product', $product->slug) }}" class="dv-card">
    {{-- Supplier CDN artwork, lazily loaded and never stretched. Products from
         suppliers that send no imagery fall back to a lettered tile rather than a
         broken image or an empty space. --}}
    <span class="dv-card-media {{ $isPortrait ? 'dv-card-media-portrait' : 'dv-card-media-landscape' }}">
        {{-- Always rendered, and covered by the image when there is one. Around 1% of
             supplier cover URLs 404, and a stored URL is not the same as a picture:
             without this the card showed a broken-image icon instead. --}}
        <span class="dv-card-fallback" aria-hidden="true">{{ strtoupper(mb_substr($cardName, 0, 1)) }}</span>

        {{-- The two-layer blurred-backdrop approach tried here previously is
             gone — it wasn't rendering the way it was meant to, and after
             repeated attempts to fix it the client asked to drop it outright
             in favour of a direct edge-to-edge fill. This crops covers that
             don't match the frame's ratio (a denomination or logo near an
             edge can be cut off) — the exact trade-off `object-fit: contain`
             was originally chosen to avoid — but is what was explicitly
             requested in its place. --}}
        @if ($cardImage)
            <img class="dv-card-media-fg" src="{{ $cardImage }}" alt="{{ $cardName }}"
                loading="lazy" decoding="async" onerror="this.remove()">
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
