{{--
    B2B partners strip, between the Vault Finder banner and the footer —
    homepage only. Purely a trust signal (aria-hidden logos, no links out):
    the four suppliers this catalogue actually integrates with (see
    app/Services/Suppliers/Connectors), not third-party consumer brands, so
    these are simple in-house wordmark chips rather than a reproduction of
    any external company's real trademarked logo artwork.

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
            'icon' => '<path d="M12 2 20 7v10l-8 5-8-5V7l8-5Z" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round"/><path d="M12 2v20M4 7l8 5 8-5" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round"/>',
        ],
        [
            'name' => 'Zendit',
            'icon' => '<path d="M13 2 4 14h7l-1 8 9-12h-7l1-8Z" fill="currentColor"/>',
        ],
        [
            'name' => 'Keybin',
            'icon' => '<circle cx="8" cy="8" r="5" fill="none" stroke="currentColor" stroke-width="1.6"/><path d="M11.5 11.5 21 21m-5 0 3-3m-7 1 2.5-2.5" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/>',
        ],
        [
            'name' => 'Reloadly',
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
                        <svg viewBox="0 0 24 24" width="22" height="22" fill="none" focusable="false">{!! $partner['icon'] !!}</svg>
                        <span>{{ $partner['name'] }}</span>
                    </div>
                @endforeach
            @endfor
        </div>
    </div>
</section>
