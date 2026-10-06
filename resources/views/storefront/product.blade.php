@extends('storefront.layout')
@section('title', $product->displayName().' — DigVault')

@section('content')
    <section class="dv-container dv-section">
        <nav class="dv-breadcrumb" aria-label="{{ __('Breadcrumb') }}">
            <a href="{{ route('shop.home') }}">{{ __('Vault') }}</a>
            <span aria-hidden="true">/</span>
            <a href="{{ route('shop.category', $product->store_category) }}">
                {{ __(\App\Services\Catalog\StoreCategory::label($product->store_category)) }}
            </a>
        </nav>

        <div class="dv-product">
            <div class="dv-product-main">
                @if ($product->image_url)
                    <figure class="dv-product-hero">
                        {{-- Around 1% of supplier cover URLs 404. The frame goes with the
                             image rather than being left behind as an empty box. --}}
                        <img src="{{ $product->image_url }}" alt="{{ $product->displayName() }}" decoding="async"
                            onerror="this.closest('.dv-product-hero').remove()">
                    </figure>
                @endif

                <h1 class="dv-product-title">{{ $product->displayName() }}</h1>

                {{-- Name, platform and restriction together, so the title alone tells a
                     buyer what they are getting and where it works. --}}
                <p class="dv-product-subtitle">
                    {{ __(\App\Services\Catalog\StoreCategory::label($product->store_category)) }}
                    @if ($product->platform)
                        &middot; {{ $product->platform }}
                    @endif
                    &middot;
                    @if (!\App\Services\Catalog\Regions::isWorldwide($product->region_code) && $product->region_code)
                        <span class="dv-subtitle-region">{{ \App\Services\Catalog\Regions::restrictionLabel($product->region_code) }}</span>
                    @else
                        {{ __('Worldwide') }}
                    @endif
                </p>

                <div class="dv-product-facts">
                    @if ($product->brand_name)
                        <span class="dv-fact"><b>{{ __('Brand') }}</b> {{ ucwords($product->brand_name) }}</span>
                    @endif
                    @if ($product->platform)
                        <span class="dv-fact"><b>{{ __('Platform') }}</b> {{ $product->platform }}</span>
                    @endif
                    <span class="dv-fact">
                        <b>{{ __('Region') }}</b>
                        {{ \App\Services\Catalog\Regions::name($product->region_code) }}
                    </span>
                    @if ($product->face_value_amount)
                        <span class="dv-fact">
                            <b>{{ __('Value') }}</b>
                            {{ number_format((float) $product->face_value_amount, 2) }}
                            {{ strtoupper((string) $product->face_value_currency) }}
                        </span>
                    @endif
                </div>

                {{-- The client's own wording, kept as they wrote it. The point of it is
                     to cut chargebacks and support tickets: a buyer who activates in
                     the wrong region cannot be refunded, because a revealed code
                     cannot be resold, so the warning has to be seen before purchase
                     rather than quoted afterwards. --}}
                @if (!\App\Services\Catalog\Regions::isWorldwide($product->region_code) && $product->region_code)
                    <div class="dv-region-warning" role="alert">
                        <p class="dv-region-warning-title">{{ __('Region lock warning') }}</p>
                        <p>
                            {{ __('This product is strictly locked to :region. Ensure your account region matches before purchasing. Refunds cannot be offered for mismatched regional activations due to the nature of digital goods.', ['region' => \App\Services\Catalog\Regions::name($product->region_code)]) }}
                        </p>
                    </div>
                @endif
            </div>

            <aside class="dv-buybox">
                <p class="dv-buybox-price">{{ $priceFormatter->format($price) }}</p>

                @if ($price['note'])
                    <p class="dv-buybox-note">{{ $price['note'] }}</p>
                @endif

                <p class="dv-buybox-stock">
                    @if ($product->hasLiveSupply())
                        {{ __('In stock, delivered instantly') }}
                    @else
                        {{ __('Currently unavailable') }}
                    @endif
                </p>

                @if (config('storefront.preview_modules') && $product->hasLiveSupply() && $price['amount'] !== null)
                    <form method="POST" action="{{ route('shop.basket.add', $product->slug) }}" class="dv-buybox-form">
                        @csrf
                        <label class="visually-hidden" for="quantity">{{ __('Quantity') }}</label>
                        <input id="quantity" type="number" name="quantity" value="1" min="1" max="20">
                        <button type="submit" class="dv-form-submit">{{ __('Seal the Vault') }}</button>
                    </form>
                @endif

                {{-- Payment is not wired yet: it needs the gateway credentials and the
                     fraud safeguards the client asked for from day one. Saying so beats
                     a checkout button that fails. --}}
                <p class="dv-buybox-soon">
                    @if (config('storefront.preview_modules'))
                        {{ __('Checkout opens soon. Add to your vault in the meantime.') }}
                    @else
                        {{ __('Checkout opens soon.') }}
                    @endif
                </p>
            </aside>
        </div>

        {{-- Everything the supplier told us about the product, below the fold. The
             brand portfolio asks for descriptions, a trailer, several images and
             system requirements; this shows whichever of them we actually have
             rather than printing empty headings. --}}
        @php($trailerEmbed = $product->embeddableVideoUrl())

        {{-- Always rendered, unlike the sibling blocks below: "How to redeem" always
             has something to show, since Product::redemptionInstructions() falls back
             to generic steps when nothing platform-specific matches. --}}
        <section class="dv-product-detail">
            @if ($product->description)
                <h2 class="dv-section-title">{{ __('About this product') }}</h2>
                {{-- Supplier-authored HTML (headings, lists), not visitor input — safe to
                     render unescaped. Escaping it here was showing raw <h4>/<ul> tags. --}}
                <div class="dv-detail-text">{!! $product->description !!}</div>
            @endif

            <h2 class="dv-section-title">{{ __('How to redeem') }}</h2>
            <ol class="dv-detail-list dv-redeem-steps">
                @foreach ($product->redemptionInstructions() as $step)
                    <li>{{ __($step) }}</li>
                @endforeach
            </ol>
        </section>

        @if ($product->requirements || $product->restrictions || count($product->gallery ?? []) > 1 || $trailerEmbed)
            <section class="dv-product-detail">
                @if (count($product->gallery ?? []) > 1)
                    <h2 class="dv-section-title">{{ __('Images') }}</h2>
                    <div class="dv-gallery">
                        @foreach (array_slice($product->gallery, 0, 6) as $image)
                            <img src="{{ $image }}" alt="{{ $product->displayName() }}" loading="lazy" decoding="async"
                                onerror="this.remove()">
                        @endforeach
                    </div>
                @endif

                @if ($trailerEmbed)
                    <h2 class="dv-section-title">{{ __('Trailer') }}</h2>
                    <div class="dv-trailer">
                        <iframe src="{{ $trailerEmbed }}" title="{{ __('Trailer') }}" loading="lazy"
                            allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share"
                            referrerpolicy="strict-origin-when-cross-origin" allowfullscreen></iframe>
                    </div>
                @endif

                @if ($product->requirements)
                    <h2 class="dv-section-title">{{ __('System requirements') }}</h2>
                    <pre class="dv-detail-list">{{ $product->requirements }}</pre>
                @endif

                @if ($product->restrictions)
                    <h2 class="dv-section-title">{{ __('Restrictions') }}</h2>
                    <pre class="dv-detail-list">{{ $product->restrictions }}</pre>
                @endif
            </section>
        @endif

        @if ($related->isNotEmpty())
            <h2 class="dv-section-title">{{ __('More in :category', ['category' => __(\App\Services\Catalog\StoreCategory::label($product->store_category))]) }}</h2>

            <div class="dv-product-grid">
                @foreach ($related as $product)
                    @include('storefront.partials.product-card')
                @endforeach
            </div>
        @endif
    </section>
@endsection
