@extends('storefront.layout')
@section('title', __('Blog — DigVault'))

@section('content')
    <section class="dv-container dv-section">
        <h1 class="dv-page-title">{{ __('From the vault') }}</h1>

        @if ($posts->isEmpty())
            <p class="dv-empty">{{ __('Nothing published yet.') }}</p>
        @else
            <div class="dv-product-grid">
                @foreach ($posts as $post)
                    <a class="dv-card" href="{{ route('shop.blog.show', $post->slug) }}">
                        <span class="dv-card-media">
                            @if ($post->hero_image)
                                <img src="{{ $post->hero_image }}" alt="" loading="lazy" onerror="this.remove()">
                            @else
                                <span class="dv-card-fallback" aria-hidden="true">DV</span>
                            @endif
                        </span>
                        <span class="dv-card-category">
                            {{ optional($post->published_at)->format('j M Y') }}
                        </span>
                        <span class="dv-card-name">{{ $post->title }}</span>
                        @if ($post->excerpt)
                            <span class="dv-card-region">{{ \Illuminate\Support\Str::limit($post->excerpt, 90) }}</span>
                        @endif
                    </a>
                @endforeach
            </div>

            <div class="dv-pagination">{{ $posts->links() }}</div>
        @endif
    </section>
@endsection
