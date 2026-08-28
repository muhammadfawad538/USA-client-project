@extends('storefront.layout')
@section('title', 'Vault picker — DigVault')

@section('content')
    <section class="dv-container dv-section">
        <h1 class="dv-page-title">Vault picker</h1>
        <p class="dv-page-note">
            Looking for something specific? Browse
            {{ number_format($total) }} items and narrow it down.
        </p>

        <form method="GET" action="{{ route('shop.picker') }}" class="dv-picker">
            <input type="search" name="q" value="{{ $filters['q'] ?? '' }}"
                placeholder="Title, brand or publisher" aria-label="Search the vault">

            <select name="category" aria-label="Category">
                <option value="">Any category</option>
                @foreach ($navCategories as $key => $definition)
                    <option value="{{ $key }}" @selected(($filters['category'] ?? '') === $key)>
                        {{ $definition['label'] }}
                    </option>
                @endforeach
            </select>

            @if (!empty($platforms))
                <select name="platform" aria-label="Platform">
                    <option value="">Any platform</option>
                    @foreach ($platforms as $platform)
                        <option value="{{ $platform }}" @selected(($filters['platform'] ?? '') === $platform)>
                            {{ $platform }}
                        </option>
                    @endforeach
                </select>
            @endif

            {{-- Full country names, as the client asked. An abbreviation in a filter is
                 a guess the shopper has to make. --}}
            <select name="region" aria-label="Region">
                <option value="">Any region</option>
                @foreach ($shopRegions as $code => $name)
                    <option value="{{ $code }}" @selected(($filters['region'] ?? '') === $code)>{{ $name }}</option>
                @endforeach
            </select>

            <button type="submit">Find it</button>

            @if (array_filter($filters))
                <a class="dv-detail-link" href="{{ route('shop.picker') }}">Clear</a>
            @endif
        </form>

        @if ($products->isEmpty())
            <p class="dv-empty">
                Nothing matched.
                @unless ($activeRegion)
                    Some products only appear once you have chosen your country above.
                @endunless
            </p>
        @else
            <p class="dv-result-count">{{ number_format($products->total()) }} items</p>

            <div class="dv-product-grid">
                @foreach ($products as $product)
                    @include('storefront.partials.product-card')
                @endforeach
            </div>

            <div class="dv-pagination">{{ $products->links() }}</div>
        @endif
    </section>
@endsection
