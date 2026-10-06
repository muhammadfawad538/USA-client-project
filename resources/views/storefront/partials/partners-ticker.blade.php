{{--
    B2B partners strip, between the Vault Finder banner and the footer —
    homepage only. Purely a trust signal (aria-hidden logos, no links out):
    the four suppliers this catalogue actually integrates with (see
    app/Services/Suppliers/Connectors).

    Real logo artwork now for all four (public/images/partners/) — the
    official wordmark/mark already carries the brand name, so the chip is
    logo-only, no adjacent text label (that would just duplicate the name
    already printed in the artwork). 'icon' is kept as a fallback for
    whenever 'logo' isn't set (or its file 404s — see the img's onerror
    below), so adding a fifth partner with no logo yet still works, it just
    won't have a name label either now; that's an acceptable trade for not
    duplicating text next to the logos that do exist.

    No CSS filter is applied to any of these <img> tags. A blanket
    brightness/invert filter was tried here for Keybin's dark wordmark and
    reverted — it recolours the WHOLE image, so it also turned Keybin's
    purple key icon white along with the text. Fixed at the source instead:
    the "KEYBIN" text pixels in keybin.png were recoloured directly (purple
    icon untouched — it's a different RGB value in that file), and the
    "zendit" text paths in zendit.svg had their fill swapped to #FFFFFF
    (the red circular mark uses separate fill values and wasn't touched).
    Relograde and Reloadly needed no change.

    The track below is the same four chips twice back to back — .dv-partners-
    track scrolls exactly -50% of its own width on a loop, so the moment it
    resets, the second copy is sitting exactly where the first one started:
    no jump, no visible seam. Extend PARTNERS (and nothing else) to add a
    fifth logo; the duplication stays automatic either way.
--}}
@php
    $dvPartners = [
        [
            'name' => 'Relograde',
            'logo' => 'images/partners/relograde.webp',
            'icon' => '<path d="M12 2 20 7v10l-8 5-8-5V7l8-5Z" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round"/><path d="M12 2v20M4 7l8 5 8-5" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round"/>',
        ],
        [
            'name' => 'Zendit',
            'logo' => 'images/partners/zendit.svg',
            'icon' => '<path d="M13 2 4 14h7l-1 8 9-12h-7l1-8Z" fill="currentColor"/>',
        ],
        [
            'name' => 'Keybin',
            'logo' => 'images/partners/keybin.png',
            'icon' => '<circle cx="8" cy="8" r="5" fill="none" stroke="currentColor" stroke-width="1.6"/><path d="M11.5 11.5 21 21m-5 0 3-3m-7 1 2.5-2.5" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/>',
        ],
        [
            'name' => 'Reloadly',
            'logo' => 'images/partners/reloadly.svg',
            'icon' => '<path d="M20 11A8 8 0 1 0 18.6 16" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/><path d="M20 4v7h-7" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/>',
        ],
    ];
@endphp
<section class="dv-container dv-section dv-partners-section" aria-hidden="true">
    <p class="dv-partners-eyebrow">{{ __('Our B2B Partners') }}</p>

    <div class="dv-partners-marquee">
        <div class="dv-partners-fade dv-partners-fade-left"></div>
        <div class="dv-partners-fade dv-partners-fade-right"></div>

        <div class="dv-partners-track">
            @for ($copy = 0; $copy < 2; $copy++)
                @foreach ($dvPartners as $partner)
                    <div class="dv-partners-chip">
                        @if (! empty($partner['logo']))
                            <img class="dv-partners-logo" src="{{ asset($partner['logo']) }}" alt="{{ $partner['name'] }}"
                                loading="lazy" decoding="async" onerror="this.remove()">
                        @else
                            <svg viewBox="0 0 24 24" width="22" height="22" fill="none" focusable="false">{!! $partner['icon'] !!}</svg>
                        @endif
                    </div>
                @endforeach
            @endfor
        </div>
    </div>
</section>
