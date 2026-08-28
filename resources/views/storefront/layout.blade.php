<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'DigVault — One Vault. Everything Digital.')</title>
    <meta name="description" content="@yield('description', 'Game keys, gaming top-ups, gift cards and software licences. Instant digital delivery.')">
    <link rel="stylesheet" href="{{ asset('css/storefront.css') }}">
</head>

<body>
    <a class="skip-link" href="#main">Skip to content</a>

    <header class="dv-header">
        <div class="dv-container dv-header-inner">
            <a href="{{ route('shop.home') }}" class="dv-logo">
                <span class="dv-logo-mark">DV</span>
                <span class="dv-logo-text">DigVault</span>
            </a>

            {{--
                A real menu below 900px. Eight links, a search box and two nav groups
                wrapped into five rows on a phone and took the whole first screen
                before anyone saw a product.

                A checkbox rather than a script: the toggle is keyboard operable on
                its own, and a menu that depends on JavaScript is a menu that is
                sometimes not there. `display: contents` keeps the wrapper out of the
                way entirely on desktop, so the layout above the breakpoint is exactly
                what it was.
            --}}
            <input type="checkbox" id="dv-menu-toggle" class="dv-menu-toggle" aria-label="Menu">
            <label for="dv-menu-toggle" class="dv-menu-button" aria-hidden="true">
                <span></span><span></span><span></span>
            </label>

            <div class="dv-header-menu">
                <nav class="dv-nav" aria-label="Categories">
                    @foreach ($navCategories as $key => $definition)
                        <a href="{{ route('shop.category', $key) }}"
                            class="dv-nav-link {{ ($category ?? null) === $key ? 'is-active' : '' }}">
                            {{ $definition['label'] }}
                        </a>
                    @endforeach
                </nav>

                <a href="{{ route('shop.new-releases') }}" class="dv-nav-link">New releases</a>
                <a href="{{ route('shop.picker') }}" class="dv-nav-link">Picker</a>
                <a href="{{ route('shop.budget') }}" class="dv-nav-link">Budget</a>

                <form action="{{ route('shop.search') }}" method="GET" class="dv-search" role="search">
                    <input type="search" name="q" value="{{ $term ?? '' }}" placeholder="Search the vault"
                        aria-label="Search products">
                    <button type="submit" aria-label="Search">Search</button>
                </form>

                {{-- Only what has been shown to the client. The rest is built and tested
                     but held back, and its routes answer 404 rather than merely losing a
                     link, because a hidden link is not concealment. --}}
                @if (config('storefront.preview_modules'))
                    <nav class="dv-account-nav" aria-label="Account">
                        <a href="{{ route('shop.blog') }}" class="dv-nav-link">Blog</a>
                        <a href="{{ route('shop.preorders') }}" class="dv-nav-link">Pre-orders</a>
                        <a href="{{ route('shop.gift-cards') }}" class="dv-nav-link">DV Gift Cards</a>
                        <a href="{{ route('shop.basket') }}" class="dv-nav-link">
                            Vault{{ isset($cart) && $cart->itemCount() ? ' ('.$cart->itemCount().')' : '' }}
                        </a>
                        @auth('customer')
                            <a href="{{ route('shop.account') }}" class="dv-nav-link">Account</a>
                        @else
                            <a href="{{ route('shop.login') }}" class="dv-nav-link">Sign in</a>
                        @endauth
                    </nav>
                @endif
            </div>
        </div>

        {{--
            Region and currency are separate controls, on purpose. The client asked for
            it: someone can browse the worldwide catalogue while seeing prices in their
            own currency, and choosing a region must not change what money they see.
        --}}
        <div class="dv-subbar">
            <div class="dv-container dv-subbar-inner">
                <form action="{{ route('shop.region') }}" method="POST" class="dv-chooser">
                    @csrf
                    <label for="region">Shopping from</label>
                    {{-- Built from what the catalogue actually holds, and named in full.
                         "Turkey" is a warning somebody acts on; "TR" is not. --}}
                    <select name="region" id="region" onchange="this.form.submit()">
                        <option value="">Worldwide products only</option>
                        @foreach ($shopRegions as $code => $name)
                            <option value="{{ $code }}" @selected($activeRegion === $code)>{{ $name }}</option>
                        @endforeach
                    </select>
                </form>

                @if ($activeRegion)
                    <span class="dv-region-note">
                        Showing worldwide products plus those redeemable in
                        {{ \App\Services\Catalog\Regions::name($activeRegion) }}.
                    </span>
                @else
                    <span class="dv-region-note">Showing products that redeem anywhere.</span>
                @endif

                <form action="{{ route('shop.currency') }}" method="POST" class="dv-chooser dv-chooser-right">
                    @csrf
                    <label for="currency">Prices in</label>
                    <select name="currency" id="currency" onchange="this.form.submit()">
                        @foreach ([$retailCurrency, 'USD', 'GBP', 'AUD', 'NZD', 'CAD'] as $code)
                            <option value="{{ $code }}" @selected($activeCurrency === $code)>{{ $code }}</option>
                        @endforeach
                    </select>
                </form>
            </div>
        </div>
    </header>

    {{-- The rotating banner. Slides come from the dashboard, so the client changes
         what is spotlighted without a deploy. --}}
    @include('storefront.partials.banner', [
        'banners'     => $topBanners ?? collect(),
        'bannerLabel' => 'Featured in the vault',
    ])

    {{-- Running promotions. Shared by a view composer, so a banner cannot appear on
         five pages and be forgotten on the sixth. --}}
    @foreach (($promotions ?? collect()) as $promotion)
        <div class="dv-promo">
            <div class="dv-container">
                <b>{{ $promotion->title }}</b>
                @if ($promotion->body) <span>{{ $promotion->body }}</span> @endif
                @if ($promotion->link_url)
                    <a href="{{ $promotion->link_url }}">{{ $promotion->link_label ?: 'Take a look' }}</a>
                @endif
            </div>
        </div>
    @endforeach

    @if (session('storefront_notice'))
        <div class="dv-notice" role="status">
            <div class="dv-container">{{ session('storefront_notice') }}</div>
        </div>
    @endif

    <main id="main">
        @yield('content')
    </main>

    <footer class="dv-footer">
        <div class="dv-container dv-footer-inner">
            <div>
                <p class="dv-footer-brand">DigVault</p>
                <p class="dv-footer-tagline">One Vault. Everything Digital.</p>
            </div>
            <p class="dv-footer-note">
                Verified digital keys, secure automated delivery, and real support when you need it.
            </p>
        </div>

        {{-- Footer links, with "request a product" among them as the client asked on
             28 Aug. Only pages that exist are listed: a footer full of dead links is
             worse than a short one. --}}
        <div class="dv-container dv-footer-links">
            <nav aria-label="Footer">
                @foreach ($navCategories as $key => $definition)
                    <a href="{{ route('shop.category', $key) }}">{{ $definition['label'] }}</a>
                @endforeach
                <a href="{{ route('shop.new-releases') }}">New releases</a>
                <a href="{{ route('shop.picker') }}">Picker</a>
                <a href="{{ route('shop.budget') }}">Budget picks</a>
                <a href="{{ route('shop.request-product') }}">Request a product</a>
            </nav>
        </div>
    </footer>
    {{-- Only where a banner is on the page. Deferred, so it never delays paint. --}}
    <script src="{{ asset('js/storefront-banner.js') }}" defer></script>
</body>

</html>
