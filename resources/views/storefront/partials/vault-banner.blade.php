{{--
    Secondary hero banner, between the main "One Vault. Everything Digital."
    hero and the category grid. Client brief: a header + CTA on the left, an
    animated "opening gold vault" showcase on the right.

    Expects: $vaultShowcase (optional) — up to four
    {title, image, url} entries built by
    CatalogueController::vaultShowcase() from real, currently-visible
    products (one per shelf: a game key, a gaming top-up, a gift card, a
    software licence). Each shelf prefers a recognisable priority brand
    (Steam, Xbox, PlayStation, Rockstar, top gift-card brands — see
    CatalogueController::VAULT_SHOWCASE_PRIORITY_BRANDS) with the newest
    release date, so this leads with trending, on-brand cover art rather
    than whatever sorts first alphabetically or invented brand imagery. A
    shelf with nothing to show is simply absent from the array; the layout
    copes with 0-4 entries.

    The floating gold keys threaded between the cards are purely decorative
    (aria-hidden) — unlike the cards, they carry no real product data.

    .dv-vault-mechanism (the door) is the piece meant to be swapped for a
    real 3D model/Lottie/video later — replace its contents, leave the
    surrounding .dv-vault-stage and .dv-vault-cards layer as they are, since
    the cards floating "out of" the vault are independent of what the door
    itself looks like.
--}}
<section class="dv-container dv-section dv-vault-banner-section">
    <div class="dv-vault-banner">
        <div class="dv-vault-banner-copy">
            <p class="dv-vault-banner-eyebrow">{{ __('Trending right now') }}</p>
            <h2 class="dv-vault-banner-title">{{ __('Unlock Top Titles & Exclusive Deals') }}</h2>
            <p class="dv-vault-banner-text">
                {{ __('Discover top chart games, trending gift cards from Steam, PSN and Xbox, and software licences — all in one vault, delivered instantly.') }}
            </p>
            <a href="{{ route('shop.picker') }}" class="dv-vault-banner-cta">
                {{ __('Explore The Vault') }}
                <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.4"
                    stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M5 12h14" /><path d="m13 6 6 6-6 6" />
                </svg>
            </a>
        </div>

        <div class="dv-vault-stage">
            <div class="dv-vault-glow" aria-hidden="true"></div>

            {{-- Swap this block's contents for a <video>, a Lottie player, or a
                 3D canvas when the client's asset is ready — .dv-vault-cards
                 below is independent of whatever lives in here. --}}
            <div class="dv-vault-mechanism" aria-hidden="true">
                <div class="dv-vault-door">
                    {{-- Eight rivets around the rim, evenly spaced. --}}
                    @for ($i = 0; $i < 8; $i++)
                        <span class="dv-vault-bolt" style="--dv-bolt-angle: {{ $i * 45 }}deg"></span>
                    @endfor

                    <div class="dv-vault-door-sheen"></div>

                    <svg class="dv-vault-wheel" viewBox="0 0 100 100" width="98" height="98" focusable="false">
                        <defs>
                            <radialGradient id="dvVaultWheelFace" cx="35%" cy="30%" r="75%">
                                <stop offset="0%" stop-color="#fff3d4" />
                                <stop offset="45%" stop-color="#f1c74a" />
                                <stop offset="100%" stop-color="#7a5200" />
                            </radialGradient>
                            <linearGradient id="dvVaultSpoke" x1="0" y1="0" x2="1" y2="1">
                                <stop offset="0%" stop-color="#ffe08a" />
                                <stop offset="100%" stop-color="#b37a08" />
                            </linearGradient>
                        </defs>
                        <circle cx="50" cy="50" r="46" fill="url(#dvVaultWheelFace)" stroke="#4a2f00" stroke-width="2" />
                        <g stroke="url(#dvVaultSpoke)" stroke-width="7" stroke-linecap="round">
                            <line x1="50" y1="9" x2="50" y2="91" />
                            <line x1="9" y1="50" x2="91" y2="50" />
                            <line x1="19" y1="19" x2="81" y2="81" />
                            <line x1="81" y1="19" x2="19" y2="81" />
                        </g>
                        <circle cx="50" cy="50" r="15" fill="url(#dvVaultWheelFace)" stroke="#4a2f00" stroke-width="2" />
                        <circle cx="50" cy="50" r="5" fill="#4a2f00" />
                    </svg>
                </div>
            </div>

            {{-- Real cover art flying out of the vault, each on its own float
                 cycle and linking straight through to that product. --}}
            <div class="dv-vault-cards">
                @foreach ($vaultShowcase ?? [] as $index => $item)
                    <a href="{{ $item['url'] }}" class="dv-vault-card dv-vault-card-{{ $index + 1 }}" title="{{ $item['title'] }}">
                        <img src="{{ $item['image'] }}" alt="{{ $item['title'] }}" loading="lazy" decoding="async"
                            onerror="this.closest('.dv-vault-card').remove()">
                    </a>
                @endforeach
            </div>

            {{-- Small gold keys drifting in the gaps between the cards —
                 decorative only, same float language as the cards but with
                 their own gentle rotation on top. Kept clear of the wheel
                 and card rectangles by their .dv-vault-key-N placement in
                 storefront.css. --}}
            <div class="dv-vault-keys" aria-hidden="true">
                @for ($i = 1; $i <= 3; $i++)
                    <svg class="dv-vault-key dv-vault-key-{{ $i }}" viewBox="0 0 40 22" width="32" height="18" focusable="false">
                        <defs>
                            {{-- Bright vault yellow, not the darker amber the
                                 earlier gradient used. --}}
                            <linearGradient id="dvVaultKeyGold{{ $i }}" x1="0" y1="0" x2="1" y2="1">
                                <stop offset="0%" stop-color="#FACC15" />
                                <stop offset="100%" stop-color="#EAB308" />
                            </linearGradient>
                        </defs>
                        {{-- Bow (head): a ring, drawn as an outer circle minus
                             an inner cutout via the even-odd fill rule. --}}
                        <path fill-rule="evenodd" fill="url(#dvVaultKeyGold{{ $i }})" stroke="#A16207" stroke-width="0.6"
                            d="M8,2.5 a7.5,7.5 0 1,0 0.01,0 Z M8,6.5 a3.5,3.5 0 1,0 0.01,0 Z" />
                        {{-- Shaft. --}}
                        <rect x="15" y="8" width="19" height="4" fill="url(#dvVaultKeyGold{{ $i }})" stroke="#A16207" stroke-width="0.6" />
                        {{-- Teeth. --}}
                        <rect x="26" y="12" width="3" height="5" fill="url(#dvVaultKeyGold{{ $i }})" stroke="#A16207" stroke-width="0.6" />
                        <rect x="31" y="12" width="3" height="8" fill="url(#dvVaultKeyGold{{ $i }})" stroke="#A16207" stroke-width="0.6" />
                    </svg>
                @endfor
            </div>
        </div>
    </div>

    @include('storefront.partials.vault-mascot-left')
</section>
