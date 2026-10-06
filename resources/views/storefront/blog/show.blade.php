@extends('storefront.layout')
@section('title', $post->title.' — DigVault')
@section('description', $post->excerpt ?? '')

@section('content')
    <section class="dv-container dv-section dv-narrow">
        <nav class="dv-breadcrumb" aria-label="{{ __('Breadcrumb') }}">
            <a href="{{ route('shop.blog') }}">{{ __('Blog') }}</a>
        </nav>

        <h1 class="dv-page-title">{{ $post->title }}</h1>
        <p class="dv-product-subtitle">{{ optional($post->published_at)->format('j M Y') }}</p>

        @if ($post->hero_image)
            <figure class="dv-product-hero">
                <img src="{{ $post->hero_image }}" alt="" decoding="async" onerror="this.remove()">
            </figure>
        @endif

        {{-- Escaped, deliberately. The body is written in the panel, and rendering it
             as raw HTML would turn the blog editor into a way to run script on every
             visitor's browser. --}}
        <div class="dv-detail-text" style="white-space:pre-wrap;">{{ $post->body }}</div>
    </section>
@endsection
