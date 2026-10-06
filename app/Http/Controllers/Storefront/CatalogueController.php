<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\Catalog\StoreCategory;
use App\Services\Storefront\StorefrontCatalog;
use App\Services\Storefront\StorefrontPrice;
use App\Services\Storefront\StorefrontVisitor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The public shop.
 *
 * Every screen here answers the same question first: what may this visitor see. That
 * is decided by StorefrontCatalog, not by the individual pages, so a rule added later
 * cannot be honoured on the category page and forgotten on the product page.
 */
class CatalogueController extends Controller
{
    public function __construct(
        private readonly StorefrontCatalog $catalogue,
        private readonly StorefrontVisitor $visitor,
        private readonly StorefrontPrice $prices,
    ) {}

    /** The primary categories previewed on the home page, in the order they're shown. */
    private const HOME_PREVIEW_CATEGORIES = [
        StoreCategory::GAME_KEYS,
        StoreCategory::GAMING_GIFT_CARDS,
        StoreCategory::GIFT_CARDS,
        StoreCategory::PAYMENT_CARDS,
        StoreCategory::SOFTWARE,
    ];

    public function home(): View
    {
        $region   = $this->visitor->region();
        $previews = collect(self::HOME_PREVIEW_CATEGORIES)->mapWithKeys(
            fn (string $key) => [$key => $this->catalogue->categoryPreview($key, $region)]
        );

        return view('storefront.home', [
            'categories'     => StoreCategory::storefrontCategories(),
            'counts'         => $this->catalogue->categoryCounts($region),
            'anywhere'       => $this->catalogue->categoryCountsAnywhere(),
            'previews'       => $previews,
            'heroMedia'      => $this->heroMedia($previews),
            'vaultShowcase'  => $this->vaultShowcase($region),
            'vaultFinder'    => $this->catalogue->vaultFinderFacets($region),
        ] + $this->shared());
    }

    /**
     * The brands the client wants leading the secondary hero banner when
     * they're in stock — recognisable names over whatever happens to sort
     * first alphabetically. Matched against `brand_name` with LIKE, so
     * "PlayStation Network" and "PSN" both match the "PlayStation" /  "PSN"
     * entries here.
     */
    private const VAULT_SHOWCASE_PRIORITY_BRANDS = [
        'Steam', 'Xbox', 'PlayStation', 'PSN', 'Rockstar',
        'Amazon', 'Google Play', 'Apple', 'Razer Gold', 'Walmart',
    ];

    /**
     * Real cover art for the secondary hero banner's "cards flying out of the
     * vault" visual, one per shelf so the client's brief (a game key, a
     * gaming top-up, a gift card, a software licence) is represented rather
     * than several of the same category. Runs its own query per shelf
     * (rather than reusing the home page's 6-deep, alphabetical preview
     * rows) since the priority brand it's after may not be among the first
     * six names in that category. A shelf with nothing to show is simply
     * skipped rather than filled with a placeholder, the same rule
     * heroMedia() follows above.
     *
     * Picking within a shelf, in order — see vaultShowcasePick(): priority
     * brand, newest release first; then any product, newest release.
     * card_image_url is deliberately NOT used here: that column only ever
     * holds a landscape alternative (see Product::getCardImageUrlAttribute()),
     * and .dv-vault-card's frame is portrait (taller than wide — see
     * storefront.css), the same shape as the plain image_url cover most
     * products already have. The regular product card and product page
     * keep using card_image_url as-is, unaffected by this.
     *
     * @return array<int, array{title: string, image: string, url: string}>
     */
    private function vaultShowcase(?string $region): array
    {
        $shelves = [
            StoreCategory::GAME_KEYS,
            StoreCategory::GAMING_GIFT_CARDS,
            StoreCategory::GIFT_CARDS,
            StoreCategory::SOFTWARE,
        ];

        return collect($shelves)
            ->map(fn (string $shelf) => $this->vaultShowcasePick($shelf, $region))
            ->filter()
            ->map(fn (Product $product) => [
                'title' => $product->displayName(),
                'image' => $product->image_url,
                'url'   => route('shop.product', $product->slug),
            ])
            ->values()
            ->all();
    }

    /** One shelf's pick for vaultShowcase() above: priority brand first, newest release either way. */
    private function vaultShowcasePick(string $shelf, ?string $region): ?Product
    {
        $base = fn () => $this->catalogue->visibleTo($region)
            ->where('store_category', $shelf)
            ->whereNotNull('image_url');

        $withPriorityBrand = fn ($query) => $query->where(function ($inner) {
            foreach (self::VAULT_SHOWCASE_PRIORITY_BRANDS as $brand) {
                $inner->orWhere('brand_name', 'like', "%{$brand}%");
            }
        });

        return $withPriorityBrand($base())->orderByDesc('release_date')->first()
            ?? $base()->orderByDesc('release_date')->first();
    }

    /**
     * Cards for the hero collage: title, cover image and a link, each one
     * clickable through to the real product (or a sensible fallback for a
     * configured campaign entry with no product behind it).
     *
     * A configured campaign list wins outright; failing that, real products
     * already fetched for the homepage's own preview rows — no second query,
     * and no artwork this project has no rights to ship (a third-party
     * platform logo, someone else's key art) standing in for it.
     *
     * Spread across shelves rather than all from one: a gift card and a
     * software box next to a couple of game keys says "everything digital"
     * the way four game covers alone does not. A gaming gift card is real
     * Steam/PSN/Xbox/Apple card art already in the catalogue, which is the
     * legitimate way to represent those platforms — not their logos, which
     * this project holds no rights to use on its own.
     *
     * @return array<int, array{title: string, image: string, url: string}>
     */
    private function heroMedia($previews): array
    {
        if (! config('storefront.hero.media_enabled', true)) {
            return [];
        }

        $limit = max(1, (int) config('storefront.hero.media_limit', 4));

        $configured = array_values(array_filter((array) config('storefront.hero.images', [])));

        if ($configured !== []) {
            return collect($configured)
                ->take($limit)
                ->map(function ($entry) {
                    // A plain string is just an image path; a campaign entry
                    // wanting its own title or destination gives an array.
                    $entry = is_array($entry) ? $entry : ['image' => $entry];

                    return [
                        'title' => $entry['title'] ?? __('Featured'),
                        'image' => $entry['image'] ?? null,
                        'url'   => $entry['url'] ?? route('shop.picker'),
                    ];
                })
                ->filter(fn (array $entry) => $entry['image'])
                ->values()
                ->all();
        }

        $shelves = [
            StoreCategory::GAME_KEYS,
            StoreCategory::GAMING_GIFT_CARDS,
            StoreCategory::SOFTWARE,
            StoreCategory::GIFT_CARDS,
            StoreCategory::PAYMENT_CARDS,
        ];

        $queues = collect($shelves)->mapWithKeys(fn (string $key) => [
            $key => $previews[$key]->filter(fn (Product $product) => $product->image_url)->values(),
        ]);

        $items = collect();

        // Round-robin across shelves so a thin category (software often has
        // few live offers) never stalls the collage — it is simply skipped
        // once its queue runs out, and another shelf fills the slot instead.
        while ($items->count() < $limit && $queues->contains(fn ($queue) => $queue->isNotEmpty())) {
            foreach ($shelves as $shelf) {
                if ($items->count() >= $limit) {
                    break;
                }

                if ($queues[$shelf]->isNotEmpty()) {
                    $product = $queues[$shelf]->shift();

                    $items->push([
                        'title' => $product->displayName(),
                        'image' => $product->image_url,
                        'url'   => route('shop.product', $product->slug),
                    ]);
                }
            }
        }

        return $items->values()->all();
    }

    public function category(Request $request, string $category): View
    {
        // A category the client sells only on the marketplaces has no page here.
        abort_unless(StoreCategory::exists($category) && StoreCategory::onStorefront($category), 404);

        $region  = $this->visitor->region();
        $filters = $request->only(['q', 'platform', 'region', 'under']);

        return view('storefront.category', [
            'category'   => $category,
            'definition' => StoreCategory::all()[$category],
            'filters'    => $filters,
            'products'   => $this->catalogue->inCategory($category, $region, $filters),
            'platforms'  => $this->catalogue->availablePlatforms($region, $category),
            'counts'     => $this->catalogue->categoryCounts($region),
        ] + $this->shared());
    }

    public function product(string $slug): View
    {
        $region  = $this->visitor->region();
        $product = $this->catalogue->findVisible($slug, $region);

        /*
         * A 404 rather than a "not available where you are" page, deliberately.
         *
         * The alternative tells a visitor the product exists and they cannot have it,
         * which for a region-locked key invites them to buy it anyway through some
         * other route and then ask us for a refund when it will not redeem.
         */
        abort_if($product === null, 404);

        return view('storefront.product', [
            'product' => $product,
            'price'   => $this->prices->forDisplay($product, $this->visitor->currency()),
            'related' => $this->catalogue->related($product, $region),
            'counts'  => $this->catalogue->categoryCounts($region),
        ] + $this->shared());
    }

    /** What has landed in the vault most recently. */
    public function newReleases(): View
    {
        $region = $this->visitor->region();

        return view('storefront.new-releases', [
            'products' => $this->catalogue->newReleases($region),
        ] + $this->shared());
    }

    /**
     * The picker.
     *
     * The client's words: "Looking for something specific in our Vault, browse over
     * 10000 items using our picker." Filters stack, so narrowing by platform and then
     * typing a title behaves the way somebody expects rather than starting over.
     */
    public function picker(Request $request): View
    {
        $region  = $this->visitor->region();
        $filters = $request->only(['q', 'category', 'platform', 'region', 'tag_platform', 'tag_type', 'price_range']);

        return view('storefront.picker', [
            'filters'     => $filters,
            'products'    => $this->catalogue->pick($region, $filters),
            // Same tag facets the home page's Vault Finder banner uses, so a
            // Platform/Price choice made there is drawn from the same list here
            // and can be shown pre-selected rather than falling back to "Any …".
            'vaultFinder' => $this->catalogue->vaultFinderFacets($region),
            'total'       => $this->catalogue->visibleTo($region)->count(),
        ] + $this->shared());
    }

    /**
     * The budget shelf, for shoppers who lead with price.
     *
     * The client asked for this on 28 Aug. Cheapest first, with a ceiling somebody
     * can set. The ceiling is checked against the real sell price on the way out,
     * not just in the query: the query works on supplier cost because the sell price
     * is worked out per product, and a heading that promises "under 5" has to mean
     * it.
     */
    public function budget(Request $request): View
    {
        $region  = $this->visitor->region();
        $under   = $request->query('under');
        $filters = ['category' => $request->query('category'), 'under' => $under];

        $products = $this->catalogue->budget($region, $filters);

        return view('storefront.budget', [
            'products'   => $products,
            'under'      => $under,
            'category'   => $request->query('category'),
            'bands'      => [5, 10, 20, 50],
            'counts'     => $this->catalogue->categoryCounts($region),
        ] + $this->shared());
    }

    /**
     * The budget shelf, for shoppers who lead with price.
     *
     * The client asked for this on 28 Aug. Cheapest first, with a ceiling somebody
     * can set. The ceiling is checked against the real sell price on the way out,
     * not just in the query: the query works on supplier cost because the sell price
     * is worked out per product, and a heading that promises "under 5" has to mean
     * it.
     */
    public function budget(Request $request): View
    {
        $region  = $this->visitor->region();
        $under   = $request->query('under');
        $filters = ['category' => $request->query('category'), 'under' => $under];

        $products = $this->catalogue->budget($region, $filters);

        return view('storefront.budget', [
            'products'   => $products,
            'under'      => $under,
            'category'   => $request->query('category'),
            'bands'      => [5, 10, 20, 50],
            'counts'     => $this->catalogue->categoryCounts($region),
        ] + $this->shared());
    }

    public function search(Request $request): View
    {
        $term   = trim((string) $request->query('q', ''));
        $region = $this->visitor->region();

        return view('storefront.search', [
            'term'     => $term,
            'products' => $term === ''
                ? $this->catalogue->visibleTo($region)->whereRaw('1 = 0')->paginate(24)
                : $this->catalogue->search($term, $region),
            'counts'   => $this->catalogue->categoryCounts($region),
        ] + $this->shared());
    }

    /**
     * Change which region's stock is shown.
     *
     * Never changes the display currency with it. The client asked for these to be
     * independent: someone in Germany may want euros while browsing the global
     * catalogue, and shopping German stock does not mean they want to change money.
     */
    /**
     * The chosen region already shows inline next to the "Shopping from" dropdown,
     * so this no longer flashes a banner on top of it — a redundant confirmation
     * for something already visible where the visitor just made the choice.
     */
    public function chooseRegion(Request $request): RedirectResponse
    {
        $this->visitor->setRegion($request->input('region'));

        return back();
    }

    public function chooseCurrency(Request $request): RedirectResponse
    {
        $this->visitor->setCurrency($request->input('currency'));

        return back();
    }

    public function chooseLocale(Request $request): RedirectResponse
    {
        $this->visitor->setLocale($request->input('locale'));

        return back();
    }

    /** What every storefront page needs: the navigation and the visitor's own choices. */
    private function shared(): array
    {
        return [
            'navCategories'   => StoreCategory::storefrontCategories(),
            // Named in full, and only regions the catalogue can actually serve.
            'shopRegions'     => $this->catalogue->availableRegions(),
            'activeRegion'    => $this->visitor->region(),
            'activeCurrency'  => $this->visitor->currency(),
            'retailCurrency'  => $this->visitor->retailCurrency(),
            'priceFormatter'  => $this->prices,
        ];
    }
}
