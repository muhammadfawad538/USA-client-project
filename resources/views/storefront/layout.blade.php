<!DOCTYPE html>
<html lang="{{ $activeLocale ?? 'en' }}" dir="{{ ($isRtl ?? false) ? 'rtl' : 'ltr' }}">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', __('DigVault — One Vault. Everything Digital.'))</title>
    <meta name="description" content="@yield('description', __('Game keys, gaming top-ups, gift cards and software licences. Instant digital delivery.'))">
    <link rel="stylesheet" href="{{ asset('css/storefront.css') }}?v={{ filemtime(public_path('css/storefront.css')) }}">

    {{-- The floating Freshworks/Freshchat widget (fw-cdn.com) has been removed:
         support now runs entirely through our own Help Center / ticket system,
         backed by the Freshdesk API on the server side (see SupportController)
         rather than a customer-facing chat embed. The mascot below links
         straight to that ticket system instead of opening a chat popup. --}}
</head>

<body>
    <a class="skip-link" href="#main">Skip to content</a>

    {{--
        Sticky on its own: a `position: sticky` element only stays pinned for as
        long as its own parent box is still on screen. .dv-subbar below is a
        separate top-level block, a sibling rather than a child of this header —
        that's what matters for the header to stay pinned through the whole
        scroll, not the order the two appear in. Nesting .dv-subbar back inside
        this header would reintroduce the bug (the header's containing block
        would shrink back down to header+subbar's combined height, so it would
        only stay "stuck" for the sliver of extra height the subbar adds).
    --}}
    <header class="dv-header-sticky">
        <div class="dv-container dv-header-inner">
            <div class="dv-header-top">
                <a href="{{ route('shop.home') }}" class="dv-logo">
                    <img src="{{ asset('images/dv-logo-mark.png') }}" alt="DigVault" class="dv-logo-mark">
                    <span class="dv-logo-text">DigVault</span>
                </a>

                {{-- The trigger sits inside the input's own box rather than beside it, so
                     the search bar reads as one control instead of an input and a
                     separate button glued together. --}}
                <form action="{{ route('shop.search') }}" method="GET" class="dv-search" role="search">
                    <input type="search" name="q" value="{{ $term ?? '' }}" placeholder="{{ __('Search the vault') }}"
                        aria-label="{{ __('Search products') }}">
                    <button type="submit" class="dv-search-submit" aria-label="{{ __('Search') }}">
                        <svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor"
                            stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <circle cx="11" cy="11" r="7"></circle>
                            <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
                        </svg>
                    </button>
                </form>

                {{-- Only what has been shown to the client. The rest is built and tested
                     but held back, and its routes answer 404 rather than merely losing a
                     link, because a hidden link is not concealment. --}}
                @if (config('storefront.preview_modules'))
                    <nav class="dv-account-nav" aria-label="{{ __('Account') }}">
                        <a href="{{ route('shop.blog') }}" class="dv-nav-link {{ request()->routeIs('shop.blog') ? 'is-active' : '' }}">{{ __('Blog') }}</a>
                        <a href="{{ route('shop.preorders') }}" class="dv-nav-link {{ request()->routeIs('shop.preorders') ? 'is-active' : '' }}">{{ __('Pre-orders') }}</a>
                        <a href="{{ route('shop.gift-cards') }}" class="dv-nav-link {{ request()->routeIs('shop.gift-cards') ? 'is-active' : '' }}">{{ __('DV Gift Cards') }}</a>
                        <a href="{{ route('shop.basket') }}" class="dv-nav-link {{ request()->routeIs('shop.basket') ? 'is-active' : '' }}">
                            {{ __('Vault') }}{{ isset($cart) && $cart->itemCount() ? ' ('.$cart->itemCount().')' : '' }}
                        </a>
                        @auth('customer')
                            @php
                                $dvCustomerName = auth('customer')->user()->name;
                                $dvNameParts    = array_values(array_filter(explode(' ', $dvCustomerName)));
                                $dvFirstName    = $dvNameParts[0] ?? $dvCustomerName;
                                $dvInitials     = mb_strtoupper(mb_substr($dvNameParts[0] ?? '', 0, 1).mb_substr($dvNameParts[1] ?? '', 0, 1));
                            @endphp
                            <div class="dv-user-menu" id="dv-user-menu">
                                <button type="button" class="dv-user-trigger {{ request()->routeIs('shop.account*') ? 'is-active' : '' }}"
                                    id="dv-user-trigger" aria-haspopup="true" aria-expanded="false" aria-controls="dv-user-dropdown">
                                    <span class="dv-avatar-badge" aria-hidden="true">{{ $dvInitials }}</span>
                                    <span class="dv-user-name">{{ $dvFirstName }}</span>
                                    <svg class="dv-chevron" viewBox="0 0 24 24" width="12" height="12" fill="none" stroke="currentColor"
                                        stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                        <path d="m6 9 6 6 6-6" />
                                    </svg>
                                </button>

                                <div class="dv-user-dropdown" id="dv-user-dropdown" role="menu" aria-label="{{ __('Account menu') }}">
                                    <a href="{{ route('shop.account') }}" class="dv-user-dropdown-link" role="menuitem">
                                        <svg class="dv-user-dropdown-icon dv-user-dropdown-icon-gold" viewBox="0 0 24 24" width="15" height="15"
                                            fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                            <path d="M20 21a8 8 0 0 0-16 0" />
                                            <circle cx="12" cy="8" r="5" />
                                        </svg>
                                        {{ __('Profile') }}
                                    </a>
                                    <a href="{{ route('shop.account') }}#security" class="dv-user-dropdown-link" role="menuitem">
                                        <span aria-hidden="true">🔑</span> {{ __('Security') }}
                                    </a>
                                    <a href="{{ route('shop.basket') }}" class="dv-user-dropdown-link" role="menuitem">
                                        <span aria-hidden="true">📦</span> {{ __('Vault') }}
                                    </a>
                                    <form method="POST" action="{{ route('shop.logout') }}" class="dv-user-dropdown-form">
                                        @csrf
                                        <button type="submit" class="dv-user-dropdown-link dv-user-dropdown-signout" role="menuitem">
                                            <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor"
                                                stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                <path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4" />
                                                <path d="m16 17 5-5-5-5" />
                                                <path d="M21 12H9" />
                                            </svg>
                                            {{ __('Sign Out') }}
                                        </button>
                                    </form>
                                </div>
                            </div>
                        @else
                            <a href="{{ route('shop.login') }}" class="dv-signin-btn {{ request()->routeIs('shop.login') ? 'is-active' : '' }}">
                                <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 21a8 8 0 0 0-16 0"/><circle cx="12" cy="8" r="5"/></svg>
                                {{ __('Sign in') }}
                            </a>
                        @endauth
                    </nav>
                @endif

                {{--
                    A real menu below 900px. The category nav plus New releases/Picker/
                    Budget took its own row before search moved up here too, and still
                    needs to collapse on a phone rather than push the search bar down
                    the screen.

                    A checkbox rather than a script: the toggle is keyboard operable on
                    its own, and a menu that depends on JavaScript is a menu that is
                    sometimes not there.
                --}}
                <input type="checkbox" id="dv-menu-toggle" class="dv-menu-toggle" aria-label="Menu">
                <label for="dv-menu-toggle" class="dv-menu-button" aria-hidden="true">
                    <span></span><span></span><span></span>
                </label>
            </div>

            <div class="dv-header-menu">
                <nav class="dv-nav" aria-label="{{ __('Categories') }}">
                    @foreach ($navCategories as $key => $definition)
                        <a href="{{ route('shop.category', $key) }}"
                            class="dv-nav-link {{ ($category ?? null) === $key ? 'is-active' : '' }}">
                            {{ __($definition['label']) }}
                        </a>
                    @endforeach
                </nav>

                <a href="{{ route('shop.new-releases') }}" class="dv-nav-link {{ request()->routeIs('shop.new-releases') ? 'is-active' : '' }}">{{ __('New releases') }}</a>
                <a href="{{ route('shop.budget') }}" class="dv-nav-link {{ request()->routeIs('shop.budget') ? 'is-active' : '' }}">{{ __('Budget') }}</a>
            </div>
        </div>
    </header>

    {{--
        Region and currency are separate controls, on purpose. The client asked for
        it: someone can browse the worldwide catalogue while seeing prices in their
        own currency, and choosing a region must not change what money they see.
    --}}
    <div class="dv-subbar">
        <div class="dv-container dv-subbar-inner">
            <form action="{{ route('shop.region') }}" method="POST" class="dv-chooser">
                @csrf
                <label for="region">{{ __('Region') }}</label>
                {{-- Built from what the catalogue actually holds, and named in full.
                     "Turkey" is a warning somebody acts on; "TR" is not. --}}
                <select name="region" id="region" onchange="this.form.submit()">
                    <option value="">{{ __('Worldwide products only') }}</option>
                    @foreach ($shopRegions as $code => $name)
                        <option value="{{ $code }}" @selected($activeRegion === $code)>{{ $name }}</option>
                    @endforeach
                </select>
            </form>

            @if ($activeRegion)
                <span class="dv-region-note">
                    {{ __('Showing worldwide products in :region.', ['region' => \App\Services\Catalog\Regions::name($activeRegion)]) }}
                </span>
            @else
                <span class="dv-region-note">{{ __('Showing products that redeem anywhere.') }}</span>
            @endif

            {{--
                The language selector. Session-backed like region and currency above
                (see StorefrontVisitor::setLocale), with a localStorage mirror purely
                as a same-browser convenience — the session is what actually drives
                which language renders, so the site works identically with
                JavaScript off.
            --}}
            <form action="{{ route('shop.locale') }}" method="POST" class="dv-chooser" id="dv-locale-form">
                @csrf
                <label for="locale">{{ __('Language') }}</label>
                <select name="locale" id="locale" onchange="this.form.submit()">
                    @foreach (($availableLocales ?? []) as $code => $meta)
                        <option value="{{ $code }}" @selected(($activeLocale ?? 'en') === $code)>{{ $meta['native'] }}</option>
                    @endforeach
                </select>
            </form>

            {{--
                Every currency the live FX feed prices, not a hand-picked few —
                the feed already covers essentially every world currency (see
                ExchangeRateProvider), so nothing here is a currency the backend
                cannot actually convert into. The retail currency and USD are
                guaranteed a place even if the feed is momentarily empty.
            --}}
            @php
                $currencyOptions = collect(array_keys(app(\App\Services\ExchangeRateProvider::class)->rates()))
                    ->push($retailCurrency)
                    ->push('USD')
                    ->map(fn ($code) => strtoupper($code))
                    ->unique()
                    ->sort()
                    ->values();
            @endphp
            <form action="{{ route('shop.currency') }}" method="POST" class="dv-chooser dv-chooser-right">
                @csrf
                <label for="currency">Prices in</label>
                <select name="currency" id="currency" onchange="this.form.submit()">
                    @foreach ($currencyOptions as $code)
                        <option value="{{ $code }}" @selected($activeCurrency === $code)>{{ $code }}</option>
                    @endforeach
                </select>
            </form>
        </div>
    </div>

    {{-- The rotating banner. Slides come from the dashboard, so the client changes
         what is spotlighted without a deploy. --}}
    @include('storefront.partials.banner', [
        'banners'     => $topBanners ?? collect(),
        'bannerLabel' => __('Featured in the vault'),
    ])

    {{-- Running promotions. Shared by a view composer, so a banner cannot appear on
         five pages and be forgotten on the sixth. --}}
    @foreach (($promotions ?? collect()) as $promotion)
        <div class="dv-promo">
            <div class="dv-container">
                <b>{{ $promotion->title }}</b>
                @if ($promotion->body) <span>{{ $promotion->body }}</span> @endif
                @if ($promotion->link_url)
                    <a href="{{ $promotion->link_url }}">{{ $promotion->link_label ?: __('Take a look') }}</a>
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
        {{-- Four columns: the brand itself, the two link lists the client asked for
             on 28 Aug (catalogue and the rest of the shop), and the registered
             operator's own details. Only pages that exist are linked — a footer
             full of dead links is worse than a short one — which is why Terms of
             Service and Privacy Policy are not here yet: neither page exists in
             this app. --}}
        <div class="dv-container dv-footer-grid">
            <div class="dv-footer-col">
                <p class="dv-footer-brand">DigVault</p>
                <p class="dv-footer-tagline">{{ __('One Vault. Everything Digital.') }}</p>
                <p class="dv-footer-note">
                    {{ __('Verified digital keys, secure automated delivery, and real support when you need it.') }}
                </p>
            </div>

            <div class="dv-footer-col">
                <p class="dv-footer-col-title">{{ __('Catalog') }}</p>
                <nav class="dv-footer-col-links" aria-label="{{ __('Catalog') }}">
                    @foreach ($navCategories as $key => $definition)
                        <a href="{{ route('shop.category', $key) }}">{{ __($definition['label']) }}</a>
                    @endforeach
                </nav>
            </div>

            <div class="dv-footer-col">
                <p class="dv-footer-col-title">{{ __('Explore') }}</p>
                <nav class="dv-footer-col-links" aria-label="{{ __('Explore') }}">
                    <a href="{{ route('shop.new-releases') }}">{{ __('New releases') }}</a>
                    <a href="{{ route('shop.picker') }}">{{ __('Picker') }}</a>
                    <a href="{{ route('shop.budget') }}">{{ __('Budget picks') }}</a>
                    <a href="{{ route('shop.request-product') }}">{{ __('Request a product') }}</a>
                </nav>
            </div>

            <div class="dv-footer-col">
                <p class="dv-footer-col-title">{{ __('Customer Service') }}</p>
                <nav class="dv-footer-col-links" aria-label="{{ __('Customer Service') }}">
                    <a href="{{ auth('customer')->check() ? route('shop.support') : route('shop.login') }}">{{ __('Support / Help Center') }}</a>
                    <a href="{{ auth('customer')->check() ? route('shop.support.create', ['category' => 'not_received']) : route('shop.login') }}">{{ __('Order Help') }}</a>
                    <a href="{{ auth('customer')->check() ? route('shop.support.create', ['category' => 'refund']) : route('shop.login') }}">{{ __('Refund Request') }}</a>
                    <a href="{{ auth('customer')->check() ? route('shop.support.create', ['category' => 'question']) : route('shop.login') }}">{{ __('General Inquiries') }}</a>
                </nav>
            </div>

            <div class="dv-footer-col">
                {{-- The client's own registered operator details, for the legal/
                     company disclosure every storefront of this kind carries — who
                     is actually running it and where they are registered. --}}
                <div class="dv-footer-legal-card">
                    <p class="dv-footer-legal-company">
                        {{ __(':company (platform operator)', ['company' => 'DigVault']) }}
                    </p>
                    <p class="dv-footer-legal-detail">
                        {{ __('Address') }}: 2/345 Armagh Street, Linwood, Christchurch 8011, New Zealand
                    </p>
                    <p class="dv-footer-legal-detail">
                        {{ __('Business Registration Number') }}: 9429053697172
                    </p>
                </div>
            </div>
        </div>

        <div class="dv-container dv-footer-bottom">
            <p class="dv-footer-copyright">
                &copy; {{ now()->year }} {{ __('DigVault. All rights reserved.') }}
            </p>
        </div>
    </footer>
    {{-- Dismissal is in-memory only (see script below) — no storage used, so
         the widget always renders here on first paint / with JS disabled,
         and any refresh brings it back even if it was just closed. --}}
    <div class="dv-mascot" id="dv-mascot" role="complementary" aria-label="{{ __('DigVault assistant') }}"
        data-support-url="{{ auth('customer')->check() ? route('shop.support') : route('shop.login') }}">
        <div class="dv-mascot-bubble">
            {{ __('Welcome to DigVault! 🎮 Need help finding a deal?') }}
        </div>
        <div class="dv-mascot-avatar-wrap">
            <button type="button" class="dv-mascot-close" id="dv-mascot-close" aria-label="{{ __('Dismiss') }}">&times;</button>
            <button type="button" class="dv-mascot-avatar" aria-label="{{ __('DigVault assistant') }}">
                <svg viewBox="0 0 64 64" width="40" height="40" aria-hidden="true" focusable="false">
                    <defs>
                        <linearGradient id="dvMascotGrad" x1="0" y1="0" x2="1" y2="1">
                            <stop offset="0%" stop-color="#9f3cff" />
                            <stop offset="100%" stop-color="#6517a8" />
                        </linearGradient>
                    </defs>
                    <circle cx="32" cy="32" r="30" fill="url(#dvMascotGrad)" stroke="#f1c74a" stroke-width="2" />
                    <circle cx="22" cy="28" r="4.5" fill="#fff" />
                    <circle cx="42" cy="28" r="4.5" fill="#fff" />
                    <circle cx="22" cy="28" r="2" fill="#1a0b2e" />
                    <circle cx="42" cy="28" r="2" fill="#1a0b2e" />
                    <path d="M20 40c4 5 20 5 24 0" stroke="#fff" stroke-width="3" fill="none" stroke-linecap="round" />
                </svg>
            </button>
        </div>
    </div>
    <script>
        (function () {
            var mascot = document.getElementById('dv-mascot');
            if (!mascot) return;

            // Dismissal is in-memory only, for the current page view — no
            // storage of any kind, so a refresh (hard or soft) always shows
            // the mascot again.
            document.getElementById('dv-mascot-close')?.addEventListener('click', function () {
                mascot.classList.add('dv-mascot-hidden');
                setTimeout(function () { mascot.remove(); }, 300);
            });

            // The mascot avatar and its welcome tooltip now link straight to
            // our own Help Center / ticket form instead of opening a chat
            // widget — the Freshworks embed has been removed entirely.
            // Bound to the avatar and the bubble specifically, not the
            // outer #dv-mascot container: the dismiss (×) button also lives
            // inside that container, and a container-level listener would
            // navigate away on every click meant to dismiss the mascot
            // instead.
            document.querySelectorAll('.dv-mascot-avatar, .dv-mascot-bubble').forEach(function (el) {
                el.style.cursor = 'pointer';
                el.addEventListener('click', function (e) {
                    e.preventDefault();
                    e.stopPropagation();
                    window.location.href = mascot.dataset.supportUrl;
                });
            });
        })();
    </script>

    {{-- The header user dropdown: click the trigger to open, click anywhere
         outside (or press Escape) to close. Deliberately click-only, not
         :hover — a hover-open menu can't offer either of those. --}}
    <script>
        (function () {
            var menu = document.getElementById('dv-user-menu');
            if (!menu) return;

            var trigger = document.getElementById('dv-user-trigger');

            function closeMenu() {
                menu.classList.remove('is-open');
                trigger.setAttribute('aria-expanded', 'false');
            }

            trigger.addEventListener('click', function (e) {
                e.stopPropagation();
                var open = menu.classList.toggle('is-open');
                trigger.setAttribute('aria-expanded', open ? 'true' : 'false');
            });

            document.addEventListener('click', function (e) {
                if (!menu.contains(e.target)) closeMenu();
            });

            document.addEventListener('keydown', function (e) {
                if (e.key === 'Escape') closeMenu();
            });
        })();
    </script>

    {{-- Only where a banner is on the page. Deferred, so it never delays paint. --}}
    <script src="{{ asset('js/storefront-banner.js') }}" defer></script>

    {{--
        The session is what actually decides the rendered language (see
        StorefrontVisitor::locale and the storefront.locale middleware) — this just
        mirrors the choice into localStorage as a same-browser convenience, and is
        never read back to drive behaviour, so the page works identically with
        JavaScript disabled.
    --}}
    <script>
        document.getElementById('locale')?.addEventListener('change', function () {
            try { localStorage.setItem('dv_locale', this.value); } catch (e) {}
        });
    </script>

    {{--
        A native <select>'s closed box sizes itself to its widest OPTION, not the
        selected one — "Central African Republic" sets the width of the region
        pill even while "Belize" is showing. `width: auto` alone cannot fix that,
        because auto is exactly what produces that behaviour. This measures the
        selected option's own text and sets an explicit width to match it, on
        load and on every change, so the pill actually tracks what is showing.

        Skipped entirely without JavaScript: the select still works, it just goes
        back to sizing on its widest option, which is a fallback rather than a
        broken control.
    --}}
    <script>
        (function () {
            function adjustSelectWidth(select) {
                var span = document.createElement('span');
                var style = window.getComputedStyle(select);

                span.style.visibility = 'hidden';
                span.style.position = 'absolute';
                span.style.whiteSpace = 'pre';
                span.style.font = style.font;
                span.textContent = select.options[select.selectedIndex]?.text ?? '';

                document.body.appendChild(span);

                var textWidth = span.getBoundingClientRect().width;
                var horizontalChrome = parseFloat(style.paddingLeft) + parseFloat(style.paddingRight)
                    + parseFloat(style.borderLeftWidth) + parseFloat(style.borderRightWidth);

                select.style.width = Math.ceil(textWidth + horizontalChrome + 4) + 'px';

                document.body.removeChild(span);
            }

            var selects = document.querySelectorAll('.dv-chooser select');

            selects.forEach(function (select) {
                adjustSelectWidth(select);
                select.addEventListener('change', function () { adjustSelectWidth(select); });
            });
        })();
    </script>
</body>

</html>
