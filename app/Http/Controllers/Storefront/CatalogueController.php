<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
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

    public function home(): View
    {
        $region = $this->visitor->region();

        return view('storefront.home', [
            'categories' => StoreCategory::storefrontCategories(),
            'counts'     => $this->catalogue->categoryCounts($region),
            'anywhere'   => $this->catalogue->categoryCountsAnywhere(),
            'featured'   => $this->catalogue->featured($region),
        ] + $this->shared());
    }

    public function category(string $category): View
    {
        // A category the client sells only on the marketplaces has no page here.
        abort_unless(StoreCategory::exists($category) && StoreCategory::onStorefront($category), 404);

        $region = $this->visitor->region();

        return view('storefront.category', [
            'category'   => $category,
            'definition' => StoreCategory::all()[$category],
            'products'   => $this->catalogue->inCategory($category, $region),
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
        $filters = $request->only(['q', 'category', 'platform', 'region']);

        return view('storefront.picker', [
            'filters'   => $filters,
            'products'  => $this->catalogue->pick($region, $filters),
            'platforms' => $this->catalogue->availablePlatforms($region),
            'total'     => $this->catalogue->visibleTo($region)->count(),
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
    public function chooseRegion(Request $request): RedirectResponse
    {
        $this->visitor->setRegion($request->input('region'));

        return back()->with('storefront_notice', $this->visitor->isShowingRegionalStock()
            ? 'Now showing global products plus those redeemable in '
                .\App\Services\Catalog\Regions::name($this->visitor->region()).'.'
            : 'Now showing worldwide products only.');
    }

    public function chooseCurrency(Request $request): RedirectResponse
    {
        $accepted = $this->visitor->setCurrency($request->input('currency'));

        return back()->with(
            'storefront_notice',
            $accepted
                ? 'Prices now shown in '.$this->visitor->currency().'.'
                : 'No published exchange rate for that currency, so prices are unchanged.'
        );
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
