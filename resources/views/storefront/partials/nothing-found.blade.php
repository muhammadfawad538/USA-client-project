{{--
    What a shopper sees when a page has no products on it.

    The client asked for this on 28 Aug: a bare "no results found" is where somebody
    decides to leave. It says why there is nothing, and offers the next thing to try,
    because on this shop the usual reason is that they have not chosen a country yet.

    Expects: $title, $body, and optionally $showRegionHint.
--}}
<div class="dv-nothing">
    <div class="dv-nothing-mark" aria-hidden="true">DV</div>

    <h2>{{ $title }}</h2>

    <p>{{ $body }}</p>

    <div class="dv-nothing-actions">
        <a class="is-primary" href="{{ route('shop.picker') }}">{{ __('Browse the picker') }}</a>
        <a href="{{ route('shop.new-releases') }}">{{ __('New releases') }}</a>
        <a href="{{ route('shop.home') }}">{{ __('Back to the vault') }}</a>
    </div>
</div>
