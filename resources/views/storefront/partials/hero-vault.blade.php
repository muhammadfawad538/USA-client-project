{{--
    Left column of the main hero: a small 3D-styled gold vault, purely
    decorative (aria-hidden). Reuses the same wheel artwork/spin animation
    as .dv-vault-wheel in vault-banner.blade.php, but with its own gradient
    ids (dvHeroVaultWheelFace/dvHeroVaultSpoke) — two SVGs on the same page
    can't share an id.

    A real bank-vault layout: .dv-hero-vault-frame (the square gold body) is
    completely static — only .dv-hero-vault-door (the circular wheel) is
    the door, hinged on transform-origin: left center, swinging to
    rotateY(80deg) to reveal .dv-hero-vault-interior (a round dark opening
    recessed in the body's face) behind it.

    Runs one synchronised 8s loop (see .dv-hero-vault-door /
    .dv-hero-vault-coin|key|mini-card in storefront.css, all on the same
    animation-duration so they stay in phase): the wheel swings open, coins/
    keys/mini cards burst out of the round opening onto the banner while
    it's open, then everything swings shut and loops. Each spilled item's
    flight path is set per-instance via --tx/--ty/--rot custom properties
    read by the shared dv-hero-vault-spill keyframe, so one keyframe covers
    every item with a different trajectory rather than one keyframe per
    item.
--}}
@php
    $coins = [
        ['tx' => 40,  'ty' => 10, 'rot' => 120],
        ['tx' => 60,  'ty' => 35, 'rot' => -140],
        ['tx' => 30,  'ty' => 55, 'rot' => 200],
        ['tx' => 75,  'ty' => 60, 'rot' => -90],
        ['tx' => 50,  'ty' => 80, 'rot' => 160],
        ['tx' => 90,  'ty' => 20, 'rot' => -60],
    ];
    $keys = [
        ['tx' => 65, 'ty' => -15, 'rot' => 40],
        ['tx' => 45, 'ty' => 70,  'rot' => -50],
    ];
    $miniCards = [
        ['tx' => 85, 'ty' => 45, 'rot' => 25],
        ['tx' => 55, 'ty' => -5, 'rot' => -30],
    ];
@endphp
<div class="dv-hero-vault" aria-hidden="true">
    <div class="dv-hero-vault-glow"></div>

    {{-- The square body never moves — only the circular wheel below does. --}}
    <div class="dv-hero-vault-frame">
        <div class="dv-hero-vault-interior"></div>

        <div class="dv-hero-vault-door">
            <div class="dv-hero-vault-door-sheen"></div>

            <svg class="dv-vault-wheel dv-hero-vault-wheel" viewBox="0 0 100 100" width="60" height="60" focusable="false">
                <defs>
                    <radialGradient id="dvHeroVaultWheelFace" cx="35%" cy="30%" r="75%">
                        <stop offset="0%" stop-color="#fff3d4" />
                        <stop offset="45%" stop-color="#f1c74a" />
                        <stop offset="100%" stop-color="#7a5200" />
                    </radialGradient>
                    <linearGradient id="dvHeroVaultSpoke" x1="0" y1="0" x2="1" y2="1">
                        <stop offset="0%" stop-color="#ffe08a" />
                        <stop offset="100%" stop-color="#b37a08" />
                    </linearGradient>
                </defs>
                <circle cx="50" cy="50" r="46" fill="url(#dvHeroVaultWheelFace)" stroke="#4a2f00" stroke-width="2" />
                <g stroke="url(#dvHeroVaultSpoke)" stroke-width="7" stroke-linecap="round">
                    <line x1="50" y1="9" x2="50" y2="91" />
                    <line x1="9" y1="50" x2="91" y2="50" />
                    <line x1="19" y1="19" x2="81" y2="81" />
                    <line x1="81" y1="19" x2="19" y2="81" />
                </g>
                <circle cx="50" cy="50" r="15" fill="url(#dvHeroVaultWheelFace)" stroke="#4a2f00" stroke-width="2" />
                <circle cx="50" cy="50" r="5" fill="#4a2f00" />
            </svg>
        </div>
    </div>

    {{-- The spill: DV coins, keys and small card shapes bursting out of the
         opening while the door is open — abstract card shapes, not real
         product art, since this column has no product data behind it (the
         fanned cards on the right already carry that). --}}
    <div class="dv-hero-vault-spill">
        @foreach ($coins as $i => $coin)
            <svg class="dv-hero-vault-coin" style="--tx: {{ $coin['tx'] }}px; --ty: {{ $coin['ty'] }}px; --rot: {{ $coin['rot'] }}deg; animation-delay: {{ $i * 0.05 }}s"
                viewBox="0 0 20 20" width="14" height="14" focusable="false">
                <circle cx="10" cy="10" r="9" fill="#f1c74a" stroke="#7a5200" stroke-width="1" />
                <circle cx="10" cy="10" r="6.5" fill="none" stroke="#a9760c" stroke-width="0.8" />
                <text x="10" y="13" text-anchor="middle" font-size="7" font-weight="700" fill="#7a5200">DV</text>
            </svg>
        @endforeach

        @foreach ($keys as $i => $key)
            <svg class="dv-hero-vault-key" style="--tx: {{ $key['tx'] }}px; --ty: {{ $key['ty'] }}px; --rot: {{ $key['rot'] }}deg; animation-delay: {{ 0.15 + $i * 0.08 }}s"
                viewBox="0 0 40 22" width="18" height="11" focusable="false">
                <defs>
                    <linearGradient id="dvHeroVaultKeyGold{{ $i }}" x1="0" y1="0" x2="1" y2="1">
                        <stop offset="0%" stop-color="#FACC15" />
                        <stop offset="100%" stop-color="#EAB308" />
                    </linearGradient>
                </defs>
                <path fill-rule="evenodd" fill="url(#dvHeroVaultKeyGold{{ $i }})" stroke="#A16207" stroke-width="0.6"
                    d="M8,2.5 a7.5,7.5 0 1,0 0.01,0 Z M8,6.5 a3.5,3.5 0 1,0 0.01,0 Z" />
                <rect x="15" y="8" width="19" height="4" fill="url(#dvHeroVaultKeyGold{{ $i }})" stroke="#A16207" stroke-width="0.6" />
                <rect x="26" y="12" width="3" height="5" fill="url(#dvHeroVaultKeyGold{{ $i }})" stroke="#A16207" stroke-width="0.6" />
                <rect x="31" y="12" width="3" height="8" fill="url(#dvHeroVaultKeyGold{{ $i }})" stroke="#A16207" stroke-width="0.6" />
            </svg>
        @endforeach

        @foreach ($miniCards as $i => $card)
            <span class="dv-hero-vault-mini-card"
                style="--tx: {{ $card['tx'] }}px; --ty: {{ $card['ty'] }}px; --rot: {{ $card['rot'] }}deg; animation-delay: {{ 0.2 + $i * 0.1 }}s"></span>
        @endforeach
    </div>
</div>
