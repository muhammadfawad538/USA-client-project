@extends('storefront.layout')
@section('title', 'New releases — DigVault')

@section('content')
    <section class="dv-container dv-section">
        <h1 class="dv-page-title">New releases</h1>
        <p class="dv-page-note">The most recent additions to the vault.</p>

        @if ($products->isEmpty())
            <p class="dv-empty">Nothing new just yet.</p>
        @else
            <div class="dv-product-grid">
                @foreach ($products as $product)
                    @include('storefront.partials.product-card')
                @endforeach
            </div>

            <div class="dv-pagination">{{ $products->links() }}</div>
        @endif
    </section>
@endsection
