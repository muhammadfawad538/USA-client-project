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

    Runs one synchronised loop, length set by config('storefront.hero_vault.
    cycle_seconds') via the --dv-hero-vault-cycle custom property (default
    8s, see .dv-hero-vault in storefront.css): the wheel swings open, coins/
    keys/mini cards burst out of the round opening onto the banner while
    it's open, then everything swings shut and loops. Each spilled item's
    flight path is set per-instance via --tx/--ty/--rot custom properties
    read by the shared dv-hero-vault-spill keyframe, so one keyframe covers
    every item with a different trajectory rather than one keyframe per
    item.

    config('storefront.hero_vault') swaps the vault BODY only — 'fallback'
    (default) is the hand-built .dv-hero-vault-frame door-swing below;
    'video' (media_path a transparent webm/mp4 URL) or 'image' (media_path
    an animated .apng/.gif or a static 3D .png/.webp render) replace it with
    a plain <video>/<img> at the same 120x120 footprint — no animation
    library involved, browsers play/animate these natively.
    .dv-hero-vault-glow/::before/::after and the .dv-hero-vault-particles
    ambient glow, and the whole coin/key/mini-card spill, are separate
    layers that render either way — decoupled from which body asset is
    showing, not baked into it.
--}}
@php
    $heroVault = config('storefront.hero_vault');
    $heroVaultMediaType = $heroVault['media_type'] ?? 'fallback';
    $heroVaultHasMedia = in_array($heroVaultMediaType, ['video', 'image'], true) && ! empty($heroVault['media_path']);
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
<div class="dv-hero-vault" aria-hidden="true" style="--dv-hero-vault-cycle: {{ (float) ($heroVault['cycle_seconds'] ?? 8) }}s">
    <div class="dv-hero-vault-glow"></div>

    {{-- Ambient embers, independent of which vault body renders below —
         see .dv-hero-vault-particles in storefront.css. Position/drift/
         timing per-instance via CSS custom properties, same pattern as the
         coin/key/mini-card spill further down. --}}
    <div class="dv-hero-vault-particles">
        @foreach ([
            ['px' => '10%', 'pb' => '15%', 'ps' => '3px', 'pd' => '3.6s', 'pdelay' => '0s',   'pdx' => '4px',  'pdy' => '-55px'],
            ['px' => '30%', 'pb' => '5%',  'ps' => '4px', 'pd' => '4.4s', 'pdelay' => '0.6s', 'pdx' => '-6px', 'pdy' => '-70px'],
            ['px' => '55%', 'pb' => '10%', 'ps' => '3px', 'pd' => '3.9s', 'pdelay' => '1.2s', 'pdx' => '5px',  'pdy' => '-60px'],
            ['px' => '75%', 'pb' => '0%',  'ps' => '5px', 'pd' => '4.8s', 'pdelay' => '0.3s', 'pdx' => '-4px', 'pdy' => '-80px'],
            ['px' => '90%', 'pb' => '20%', 'ps' => '3px', 'pd' => '4s',   'pdelay' => '1.8s', 'pdx' => '6px',  'pdy' => '-50px'],
        ] as $particle)
            <span class="dv-hero-vault-particle" style="--px: {{ $particle['px'] }}; --pb: {{ $particle['pb'] }}; --ps: {{ $particle['ps'] }}; --pd: {{ $particle['pd'] }}; --pdelay: {{ $particle['pdelay'] }}; --pdx: {{ $particle['pdx'] }}; --pdy: {{ $particle['pdy'] }}"></span>
        @endforeach
    </div>

    @if ($heroVaultHasMedia && $heroVaultMediaType === 'video')
        <video class="dv-hero-vault-media" src="{{ $heroVault['media_path'] }}" autoplay muted loop playsinline></video>
    @elseif ($heroVaultHasMedia && $heroVaultMediaType === 'image')
        {{-- APNG/GIF animate on their own once loaded; a plain PNG/WebP just
             sits static — no JS needed either way. --}}
        <img class="dv-hero-vault-media" src="{{ $heroVault['media_path'] }}" alt="">
    @else
        {{-- A true circular vault, scaled up from the previous pass:
             .dv-hero-vault-frame is the GOLD outer ring (back from the dark
             metallic tried last round — brand feedback wants it gold, just
             thicker), sized well past .dv-hero-vault-face so the rim reads
             as substantial rather than a thin edge. .dv-hero-vault-rivet
             spans are evenly placed around that rim via the clock-hands
             technique (rotate around the rivet's own centred point, then
             translate outward), one shared angle step per rivet via --i.
             Only the wheel/door still moves — everything else here is
             static dressing around it. --}}
        <div class="dv-hero-vault-frame">
            <div class="dv-hero-vault-rivets" aria-hidden="true">
                @for ($i = 0; $i < 12; $i++)
                    <span class="dv-hero-vault-rivet" style="--i: {{ $i }}"></span>
                @endfor
            </div>

            <div class="dv-hero-vault-face">
                <div class="dv-hero-vault-interior"></div>

                <div class="dv-hero-vault-door">
                    <div class="dv-hero-vault-door-sheen"></div>

                    <svg class="dv-vault-wheel dv-hero-vault-wheel" viewBox="0 0 100 100" width="66" height="66" focusable="false">
                        <defs>
                            {{-- Silver/chrome — only the swinging door itself, not
                                 the outer frame, which stays gold to match the
                                 brand. #F5F7FA -> #B8C2CC -> #707C89 per spec. --}}
                            <radialGradient id="dvHeroVaultWheelFace" cx="35%" cy="30%" r="75%">
                                <stop offset="0%" stop-color="#F5F7FA" />
                                <stop offset="45%" stop-color="#B8C2CC" />
                                <stop offset="100%" stop-color="#707C89" />
                            </radialGradient>
                            {{-- Bright chrome highlight running along each spoke. --}}
                            <linearGradient id="dvHeroVaultSpoke" x1="0" y1="0" x2="1" y2="1">
                                <stop offset="0%" stop-color="#FFFFFF" />
                                <stop offset="55%" stop-color="#C7D0D8" />
                                <stop offset="100%" stop-color="#707C89" />
                            </linearGradient>
                        </defs>
                        <circle cx="50" cy="50" r="46" fill="url(#dvHeroVaultWheelFace)" stroke="#3a4147" stroke-width="2" />

                        {{-- 4 handle sticks projecting from the hub, each ending in
                             its own grip knob that pokes just past the face's own
                             edge (r=46) — an authentic vault-wheel handle rather
                             than a flat cross painted on the face. Drawn from
                             centre outward; the hub circle below paints over
                             their inner ends so they read as emerging from it. --}}
                        <g stroke="url(#dvHeroVaultSpoke)" stroke-width="9" stroke-linecap="round">
                            <line x1="50" y1="50" x2="50" y2="8" />
                            <line x1="50" y1="50" x2="50" y2="92" />
                            <line x1="50" y1="50" x2="8" y2="50" />
                            <line x1="50" y1="50" x2="92" y2="50" />
                        </g>
                        <circle cx="50" cy="8" r="4.5" fill="url(#dvHeroVaultWheelFace)" stroke="#3a4147" stroke-width="1.5" />
                        <circle cx="50" cy="92" r="4.5" fill="url(#dvHeroVaultWheelFace)" stroke="#3a4147" stroke-width="1.5" />
                        <circle cx="8" cy="50" r="4.5" fill="url(#dvHeroVaultWheelFace)" stroke="#3a4147" stroke-width="1.5" />
                        <circle cx="92" cy="50" r="4.5" fill="url(#dvHeroVaultWheelFace)" stroke="#3a4147" stroke-width="1.5" />

                        <circle cx="50" cy="50" r="15" fill="url(#dvHeroVaultWheelFace)" stroke="#3a4147" stroke-width="2" />
                        {{-- Small bright glint on the hub, offset off-centre like
                             a real specular highlight rather than a flat dot. --}}
                        <circle cx="46" cy="46" r="3" fill="#FFFFFF" opacity="0.85" />
                        <circle cx="50" cy="50" r="5" fill="#3a4147" />
                    </svg>
                </div>
            </div>
        </div>
    @endif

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
