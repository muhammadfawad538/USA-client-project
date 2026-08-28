@extends('storefront.layout')
@section('title', 'DigVault — One Vault. Everything Digital.')

@section('content')
    <section class="dv-hero">
        <div class="dv-container">
            <h1 class="dv-hero-title">One Vault. Everything Digital.</h1>
            <p class="dv-hero-text">
                Game keys, gaming top-ups, gift cards and software licences.
                Delivered instantly, priced without the nonsense.
            </p>
        </div>
    </section>

    <section class="dv-container dv-section">
        <h2 class="dv-section-title">Browse the vault</h2>

        <div class="dv-category-grid">
            {{-- A category with nothing anywhere is not a category, it is a gap in the
                 data. Showing "Other, 0 products" as something to browse invites a
                 click on an empty page. --}}
            @foreach ($categories as $key => $definition)
                @continue(($anywhere[$key] ?? 0) === 0)

                <a href="{{ route('shop.category', $key) }}" class="dv-category-tile">
                    <span class="dv-category-name">{{ $definition['label'] }}</span>
                    <span class="dv-category-count">
                        @if (($counts[$key] ?? 0) > 0)
                            {{ number_format($counts[$key]) }}
                            {{ \Illuminate\Support\Str::plural('product', $counts[$key]) }}
                        @else
                            {{-- There is stock, it is just all country-locked. Saying
                                 "0 products" here reads as a broken shop. --}}
                            {{ number_format($anywhere[$key]) }} available by country
                        @endif
                    </span>
                </a>
            @endforeach
        </div>
    </section>

    @if ($featured->isNotEmpty())
        <section class="dv-container dv-section">
            <h2 class="dv-section-title">In the vault right now</h2>

            <div class="dv-product-grid">
                @foreach ($featured as $product)
                    @include('storefront.partials.product-card')
                @endforeach
            </div>
        </section>
    @endif
@endsection
