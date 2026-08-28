<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Models\BlogPost;
use App\Services\Catalog\StoreCategory;
use App\Services\Storefront\StorefrontPrice;
use App\Services\Storefront\StorefrontVisitor;
use Illuminate\View\View;

/**
 * The public blog.
 *
 * Only live posts are reachable, including by direct URL. A draft or a scheduled post
 * is not published, and serving one because somebody knew the slug would make the
 * publish date meaningless.
 */
class BlogController extends Controller
{
    public function __construct(
        private readonly StorefrontVisitor $visitor,
        private readonly StorefrontPrice $prices,
    ) {}

    public function index(): View
    {
        return view('storefront.blog.index', [
            'posts' => BlogPost::live()->latest('published_at')->paginate(9),
        ] + $this->chrome());
    }

    public function show(string $slug): View
    {
        $post = BlogPost::live()->where('slug', $slug)->firstOrFail();

        return view('storefront.blog.show', ['post' => $post] + $this->chrome());
    }

    private function chrome(): array
    {
        return [
            'navCategories'  => StoreCategory::storefrontCategories(),
            'shopRegions'    => app(\App\Services\Storefront\StorefrontCatalog::class)->availableRegions(),
            'activeRegion'   => $this->visitor->region(),
            'activeCurrency' => $this->visitor->currency(),
            'retailCurrency' => $this->visitor->retailCurrency(),
            'priceFormatter' => $this->prices,
        ];
    }
}
