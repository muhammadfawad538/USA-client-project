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
            'vaultShowcase'  => $this->vaultShowcase($previews),
            'vaultFinder'    => $this->catalogue->vaultFinderFacets($region),
        ] + $this->shared());
    }

    /**
     * Real cover art for the secondary hero banner's "cards flying out of the
     * vault" visual, one per shelf so the client's brief (a game key, a
     * gaming top-up, a gift card) is represented rather than three of the
     * same category. Reuses the previews already fetched for the page —
     * no extra queries — and a shelf with nothing to show (out of stock,
     * or no product there has a usable image) is simply skipped rather than
     * filled with a placeholder, the same rule heroMedia() follows above.
     *
     * @return array<int, array{title: string, image: string, url: string}>
     */
    private function vaultShowcase($previews): array
    {
        $shelves = [
            StoreCategory::GAME_KEYS,
            StoreCategory::GAMING_GIFT_CARDS,
            StoreCategory::GIFT_CARDS,
        ];

        return collect($shelves)
            ->map(fn (string $shelf) => ($previews[$shelf] ?? collect())
                ->first(fn (Product $product) => $product->card_image_url))
            ->filter()
            ->map(fn (Product $product) => [
                'title' => $product->displayName(),
                'image' => $product->card_image_url,
                'url'   => route('shop.product', $product->slug),
            ])
            ->values()
            ->all();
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
