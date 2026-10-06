{{--
    Bottom-left homepage mascot: a gold vault character with a classic
    double-ended spanner and a spinning star dial, a smaller (~60% of body
    size) door panel hinged to its lower-left edge with a dense pile of
    small DV coins cascading out of it, per the client's sketch. Fixed to
    the viewport bottom-left corner, same as .dv-mascot on the right (see
    storefront.css) — it does not scroll with the page, and gently bobs via
    the float-mascot animation there.

    Config: config('storefront.left_mascot') — 'enabled' toggles the whole
    thing off, 'media_type' picks what .dv-left-mascot-stage renders:
      - 'video'   : media_path is a transparent webm/mp4 URL, looped/muted.
      - 'image'   : media_path is a static or animated image URL — animated
                    (.apng/.gif) or static 3D render (.png/.webp), all just a
                    plain <img>, since browsers animate APNG/GIF natively
                    with no player/library needed.
      - 'fallback': the hand-built SVG/CSS character + coins below, used
                    whenever no real asset is configured yet.

    No animation library is loaded for any of these — all three are native
    browser media elements. (A JSON-driven player, e.g. Lottie, was wired in
    here at one point and then deliberately removed in favour of this
    simpler standard-asset-only pipeline; don't reintroduce one without
    asking first.)
--}}
@php
    $leftMascot = config('storefront.left_mascot');
@endphp

@if (($leftMascot['enabled'] ?? false))
    <div class="dv-left-mascot" id="dv-left-mascot">
        {{-- .dv-left-mascot-stage is 182x150, but the vault character itself
             (SVG viewBox 230x190, uniformly scaled to fit) only occupies
             part of that box — legs and the coin pile extend well below the
             vault body, and the spanner extends above/right of it. Anchoring
             the close button to the stage's own top-right corner therefore
             still lands it in the empty air above the actual gold vault
             square, not tight against it.

             .dv-vault-art-box is a tight, non-rendered anchor div sized and
             positioned to match the vault body <rect> (x=96 y=60 w=84 h=86
             in the SVG's 230x190 viewBox) at its actual rendered scale
             (230x190 -> 182x150, i.e. ~0.79x): left 76px, top 47px,
             width 66px, height 68px. The button sits on its top-right
             corner exactly the way .dv-mascot-close sits on the corner of
             .dv-mascot-avatar-wrap (the right-hand widget's tight circular
             avatar wrapper) rather than on the corner of that widget's
             whole outer box. The video/image branches fill the full stage
             already, so they use the stage itself as their art box. --}}
        <div class="dv-left-mascot-stage">
            @if ($leftMascot['media_type'] === 'video' && ! empty($leftMascot['media_path']))
                <div class="dv-vault-art-box dv-vault-art-box-full">
                    <button type="button" class="dv-left-mascot-close" id="dv-left-mascot-close" aria-label="{{ __('Close mascot') }}">&times;</button>
                </div>
                <video class="dv-left-mascot-video" src="{{ $leftMascot['media_path'] }}" aria-hidden="true"
                    autoplay muted loop playsinline></video>
            @elseif ($leftMascot['media_type'] === 'image' && ! empty($leftMascot['media_path']))
                <div class="dv-vault-art-box dv-vault-art-box-full">
                    <button type="button" class="dv-left-mascot-close" id="dv-left-mascot-close" aria-label="{{ __('Close mascot') }}">&times;</button>
                </div>
                {{-- APNG/GIF animate on their own once loaded; a plain PNG/WebP
                     just sits static — no JS needed either way. --}}
                <img class="dv-left-mascot-image" src="{{ $leftMascot['media_path'] }}" alt="" aria-hidden="true">
            @else
                <div class="dv-vault-art-box dv-vault-art-box-tight">
                    <button type="button" class="dv-left-mascot-close" id="dv-left-mascot-close" aria-label="{{ __('Close mascot') }}">&times;</button>
                </div>
                {{-- Fallback, matching the client's sketch: a square gold
                     vault-box character with a spinning star/dial lock on
                     its face, curved outward-flaring legs, and a real
                     double-ended spanner held upright in its one (right)
                     hand — no left arm, per the sketch. A vertical door
                     panel hangs open flat to the left on two hinges, with a
                     dense pile of small DV coins cascading out of its
                     bottom onto the ground. --}}
                <svg class="dv-left-mascot-character" viewBox="0 0 230 190" width="182" height="150" focusable="false" aria-hidden="true">
                    <defs>
                        <linearGradient id="dvLeftMascotGold" x1="0" y1="0" x2="1" y2="1">
                            <stop offset="0%" stop-color="#fff3d4" />
                            <stop offset="45%" stop-color="#f1c74a" />
                            <stop offset="100%" stop-color="#a9760c" />
                        </linearGradient>
                        <linearGradient id="dvLeftMascotSilver" x1="0" y1="0" x2="1" y2="1">
                            <stop offset="0%" stop-color="#E2E8F0" />
                            <stop offset="100%" stop-color="#94A3B8" />
                        </linearGradient>
                    </defs>

                    {{-- Legs: smooth curves that flare outward at the foot. --}}
                    <path d="M126 130q-10 20 -2 40q2 6 10 4" fill="none" stroke="#a9760c" stroke-width="6" stroke-linecap="round" />
                    <path d="M150 130q10 20 2 40q-2 6 -10 4" fill="none" stroke="#a9760c" stroke-width="6" stroke-linecap="round" />

                    {{-- Vault door: a vertical panel hinged flat to the
                         body's left edge, not rotated — matching the
                         sketch's straight-on open door. Scaled to ~60% of
                         the body (50x54 against the body's 84x86), so it
                         reads as one compartment door rather than a second
                         body. Its top edge sits near the body's middle, its
                         bottom near the body's own bottom edge. Its small
                         grid of dots stands in for an inner locking
                         mechanism.

                         Grouped on its own so .dv-left-mascot-door (in
                         storefront.css) can swing it open/shut on its hinge
                         (the right edge, against the pins below) without
                         touching the rest of the character — a CSS
                         transform on a lone <rect> would work the same way,
                         but grouping keeps the door panel and its inner
                         bevel/dots swinging together as one piece. --}}
                    {{-- The whole door group (face + interior bevel/dots)
                         now fades out to fully invisible at rest (see
                         .dv-left-mascot-door in storefront.css) rather than
                         just the interior — nothing renders here at all
                         when closed, so there is no edge/side sliver left
                         to bleed through no matter how it's squashed. --}}
                    {{-- Door group: bounded tightly inside the body hinge at x=96 when closed.
                         Opacity is strictly forced to 0 at rest, rendering ONLY during open animation. --}}
            
                    <g class="dv-left-mascot-door" style="transform-origin: 96px 103px;">
                        {{-- Main Door Face --}}
                        <rect x="48" y="82" width="48" height="42" rx="6" fill="url(#dvLeftMascotGold)" stroke="#7a5200" stroke-width="2" />

                        {{-- Inner Bevel/Border Line --}}
                        <rect x="51" y="85" width="42" height="36" rx="4" fill="none" stroke="#ffe58f" stroke-width="1" opacity="0.6" />

                        {{-- 4 Door Dots (Die Pattern) --}}
                        <circle cx="58" cy="92" r="2.5" fill="#5c3d00" />
                        <circle cx="86" cy="92" r="2.5" fill="#5c3d00" />
                        <circle cx="58" cy="114" r="2.5" fill="#5c3d00" />
                        <circle cx="86" cy="114" r="2.5" fill="#5c3d00" />
                    </g>

                    <!-- {{-- Hinge pins joining the door to the body. --}}
                    <circle cx="97" cy="100" r="3.5" fill="#5c3d00" stroke="#f1c74a" stroke-width="1" />
                    <circle cx="97" cy="142" r="3.5" fill="#5c3d00" stroke="#f1c74a" stroke-width="1" /> -->

                    {{-- Body: square gold vault box, rounded corners. --}}
                    <rect x="96" y="60" width="84" height="86" rx="14" fill="url(#dvLeftMascotGold)"
                        stroke="#7a5200" stroke-width="2" />
                    {{-- Inner bevel, like a safe door face. --}}
                    <rect x="104" y="68" width="68" height="70" rx="9" fill="none" stroke="#7a5200" stroke-width="1.5" opacity="0.5" />

                    {{-- Star / dial lock, centred on the face. The outer <g>
                         only positions it (an SVG transform attribute); the
                         inner <g> is what CSS spins, kept separate because a
                         CSS transform/rotate on an element overrides its own
                         transform attribute rather than combining with it. --}}
                    <g transform="translate(138 103)">
                        <g class="dv-left-mascot-dial" stroke="#7a5200" stroke-width="4" stroke-linecap="round">
                            <line x1="0" y1="-16" x2="0" y2="16" />
                            <line x1="-16" y1="0" x2="16" y2="0" />
                            <line x1="-11" y1="-11" x2="11" y2="11" />
                            <line x1="-11" y1="11" x2="11" y2="-11" />
                            <circle cx="0" cy="0" r="5" fill="#7a5200" stroke="none" />
                        </g>
                    </g>

                    {{-- Right arm, gripping the wrench's handle. --}}
                    <path d="M178 90c7 0 12 4 14 10" stroke="#a9760c" stroke-width="7" fill="none" stroke-linecap="round" />

                    {{-- Classic double-ended open spanner, modelled on a real
                         wrench photo: smooth curved crescent jaws at each
                         end tapering into a central handle bar, all as one
                         closed path so the silhouette reads as forged metal
                         rather than assembled blocks. --}}
                    <g transform="translate(192 100) rotate(-22) scale(0.46)">
                        <path
                            d="M -14,-30
                               C -14,-38 -9,-43 -3,-44
                               L -3,-38
                               C -3,-34 -2,-32 0,-31
                               C 2,-32 3,-34 3,-38
                               L 3,-44
                               C 9,-43 14,-38 14,-30
                               C 14,-22 9,-18 6,-14
                               L 5,14
                               C 9,18 14,22 14,30
                               C 14,38 9,43 3,44
                               L 3,38
                               C 3,34 2,32 0,31
                               C -2,32 -3,34 -3,38
                               L -3,44
                               C -9,43 -14,38 -14,30
                               C -14,22 -9,18 -6,14
                               L -5,-14
                               C -9,-18 -14,-22 -14,-30
                               Z"
                            fill="url(#dvLeftMascotSilver)" stroke="#334155" stroke-width="2.5" stroke-linejoin="round" />
                    </g>

                    {{-- A dense pile of small, flat stamped DV coins
                         cascading out of the door's bottom opening — sized
                         well down from the earlier few large coins so it
                         reads as a proper cascade rather than a handful. --}}
                    @foreach ([
                        ['cx' => 78, 'cy' => 150, 'r' => 5, 'class' => 'dv-left-mascot-coin dv-left-mascot-coin-1'],
                        ['cx' => 64, 'cy' => 156, 'r' => 6, 'class' => 'dv-left-mascot-coin dv-left-mascot-coin-2'],
                        ['cx' => 88, 'cy' => 158, 'r' => 5],
                        ['cx' => 52, 'cy' => 160, 'r' => 6],
                        ['cx' => 38, 'cy' => 156, 'r' => 5],
                        ['cx' => 26, 'cy' => 162, 'r' => 6],
                        ['cx' => 14, 'cy' => 170, 'r' => 5],
                        ['cx' => 30, 'cy' => 174, 'r' => 6],
                        ['cx' => 46, 'cy' => 170, 'r' => 5],
                        ['cx' => 60, 'cy' => 174, 'r' => 6],
                        ['cx' => 74, 'cy' => 170, 'r' => 5],
                        ['cx' => 20, 'cy' => 180, 'r' => 5],
                        ['cx' => 38, 'cy' => 184, 'r' => 6],
                        ['cx' => 54, 'cy' => 182, 'r' => 5],
                        ['cx' => 68, 'cy' => 184, 'r' => 5],
                    ] as $coin)
                        <g class="{{ $coin['class'] ?? '' }}">
                            <circle cx="{{ $coin['cx'] }}" cy="{{ $coin['cy'] }}" r="{{ $coin['r'] }}" fill="#f1c74a" stroke="#7a5200" stroke-width="0.8" />
                            <circle cx="{{ $coin['cx'] }}" cy="{{ $coin['cy'] }}" r="{{ $coin['r'] - 1.5 }}" fill="none" stroke="#a9760c" stroke-width="0.6" />
                            @if ($coin['r'] >= 6)
                                <text x="{{ $coin['cx'] }}" y="{{ $coin['cy'] + 2 }}" text-anchor="middle" font-size="4" font-weight="700" fill="#7a5200">DV</text>
                            @endif
                        </g>
                    @endforeach
                </svg>
            @endif
        </div>
    </div>

    {{-- Like .dv-mascot (right-hand widget), dismissal is in-memory only —
         no storage of any kind, so a refresh (hard or soft) always shows
         the mascot again. --}}
    <script>
        (function () {
            var STORAGE_KEY = 'left_mascot_dismissed';
            var mascot = document.getElementById('dv-left-mascot');

            try {
                // Clean up legacy persisted dismissal from earlier builds of
                // this feature, so no one stays stuck permanently hidden.
                localStorage.removeItem(STORAGE_KEY);
                sessionStorage.removeItem(STORAGE_KEY);
            } catch (e) {}

            if (!mascot) return;

            document.getElementById('dv-left-mascot-close')?.addEventListener('click', function () {
                mascot.classList.add('dv-left-mascot-hidden');
                setTimeout(function () { mascot.remove(); }, 300);
            });
        })();
    </script>
@endif
