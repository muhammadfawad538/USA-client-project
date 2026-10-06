{{--
    A rotating banner.

    The client asked for movement rather than the static banners competitors use, and
    was specific that it must be slow enough not to distract. So it crossfades on a
    long timer instead of sliding, there are no auto-playing effects beyond opacity,
    and anyone who has asked their system for reduced motion gets the first slide and
    nothing moving at all.

    One slide needs no rotation, so it renders as a plain banner with no script.

    Expects: $banners (a collection) and optionally $bannerLabel.
--}}
@if ($banners->isNotEmpty())
    @php($seconds = max(3, (int) config('storefront.banner.seconds_per_slide', 8)))

    <section class="dv-banner"
        aria-label="{{ $bannerLabel ?? __('Featured') }}"
        @if ($banners->count() > 1) data-rotate="{{ $seconds * 1000 }}" @endif>

        @foreach ($banners as $index => $banner)
            <div class="dv-banner-slide {{ $index === 0 ? 'is-on' : '' }}"
                @if ($index > 0) aria-hidden="true" @endif>

                @if ($banner->image_url)
                    <img class="dv-banner-art" src="{{ $banner->image_url }}" alt=""
                        loading="{{ $index === 0 ? 'eager' : 'lazy' }}" onerror="this.remove()">
                @endif

                <div class="dv-container dv-banner-copy">
                    <p class="dv-banner-headline">{{ $banner->headline }}</p>

                    @if ($banner->subhead)
                        <p class="dv-banner-subhead">{{ $banner->subhead }}</p>
                    @endif

                    @if ($banner->link_url)
                        <a class="dv-banner-cta" href="{{ $banner->link_url }}">
                            {{ $banner->link_label ?: __('Take a look') }}
                        </a>
                    @endif
                </div>
            </div>
        @endforeach

        @if ($banners->count() > 1)
            {{-- Real buttons, so it can be driven from a keyboard rather than only
                 watched. --}}
            <div class="dv-banner-dots" role="tablist" aria-label="{{ __('Choose a slide') }}">
                @foreach ($banners as $index => $banner)
                    <button type="button" role="tab" class="dv-banner-dot {{ $index === 0 ? 'is-on' : '' }}"
                        data-slide="{{ $index }}"
                        aria-selected="{{ $index === 0 ? 'true' : 'false' }}"
                        aria-label="{{ __('Slide :number', ['number' => $index + 1]) }}"></button>
                @endforeach
            </div>
        @endif
    </section>
@endif
