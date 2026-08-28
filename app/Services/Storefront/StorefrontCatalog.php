<?php

namespace App\Services\Storefront;

use App\Models\Product;
use App\Services\Catalog\StoreCategory;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * What a visitor to the storefront is allowed to see.
 *
 * The client's rule, from the brand portfolio and their clarification on 24 Aug:
 * global products always show, whatever region the visitor has chosen, and
 * region-locked products appear only for visitors in that region. None of this
 * applies to the marketplaces, which carry the whole catalogue.
 *
 * The reason it is a rule rather than a preference: the storefront is the client's
 * own shop and their own reputation. A buyer shown a key that will not redeem where
 * they live is a refund, a complaint and a lost customer, and it is entirely
 * avoidable because the supplier told us the region at import.
 *
 * On top of that, only products we can actually supply are listed. A product with no
 * live offer has no price and cannot be fulfilled, so putting it on a page is
 * advertising something we cannot sell.
 */
class StorefrontCatalog
{
    /**
     * Products a visitor in this region may see. Null region means global only.
     *
     * Pre-orders are excluded unless asked for. A shopper looking at Game Keys expects
     * to buy something now, and an unreleased title in that grid is one they would add
     * to a basket and wait for a key that does not exist. They have their own page.
     */
    public function visibleTo(?string $region, bool $includePreorders = false): Builder
    {
        $region = $region ? strtoupper(trim($region)) : null;

        return Product::query()
            ->whereNotNull('store_category')
            ->when(! $includePreorders, fn (Builder $query) => $query->where('is_preorder', false))
            // Belt and braces alongside storefront_visibility: a category taken off
            // the shop is excluded here too, so a product classified before the rule
            // changed cannot appear until it is reclassified.
            ->whereIn('store_category', array_keys(StoreCategory::storefrontCategories()))
            ->where(function (Builder $query) use ($region) {
                // Global stock, always, regardless of the toggle. The client was
                // explicit about this: the toggle adds to what is shown, it never
                // takes the global catalogue away.
                $query->where('storefront_visibility', StoreCategory::VISIBLE_GLOBALLY);

                if ($region !== null) {
                    $query->orWhere(function (Builder $regional) use ($region) {
                        $regional
                            ->where('storefront_visibility', StoreCategory::VISIBLE_IN_REGION)
                            ->where('region_code', $region);
                    });
                }
            })
            // Only what a purchase could actually be fulfilled from.
            ->whereHas('supplierOffers', fn ($offers) => $offers->routable())
            ->with(['supplierOffers' => fn ($offers) => $offers->routable()]);
    }

    /** One category's products, newest first, for a visitor in this region. */
    public function inCategory(string $category, ?string $region, int $perPage = 24): LengthAwarePaginator
    {
        return $this->visibleTo($region)
            ->where('store_category', $category)
            ->orderBy('name')
            ->paginate($perPage)
            ->withQueryString();
    }

    /** A keyword search across everything the visitor may see. */
    public function search(string $term, ?string $region, int $perPage = 24): LengthAwarePaginator
    {
        return $this->visibleTo($region)
            ->where(function (Builder $query) use ($term) {
                $query->where('name', 'like', '%'.$term.'%')
                    ->orWhere('brand_name', 'like', '%'.$term.'%');
            })
            ->orderBy('name')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * One product, or null if this visitor may not see it.
     *
     * Deliberately goes through the same visibility rules rather than fetching by
     * slug directly. A region-locked product's page is as much a promise as its card
     * on a category page, and a shared link should not be a way around the rule.
     */
    public function findVisible(string $slug, ?string $region, bool $includePreorders = false): ?Product
    {
        return $this->visibleTo($region, $includePreorders)->where('slug', $slug)->first();
    }

    /**
     * How many products a category holds for someone, somewhere.
     *
     * The visitor-facing count is honest but reads badly on its own: nearly every
     * non-gaming gift card is locked to a country, so a shopper who has not chosen
     * one sees "Gift Cards, 0 products" above a catalogue of nearly nine thousand.
     * Knowing there is stock behind a country choice is what turns an empty shelf
     * into a prompt.
     *
     * @return array<string, int>
     */
    public function categoryCountsAnywhere(): array
    {
        return \Illuminate\Support\Facades\Cache::remember(
            'storefront.category-counts-anywhere',
            now()->addMinutes(30),
            fn () => $this->countCategoriesAnywhere(),
        );
    }

    /** @return array<string, int> */
    private function countCategoriesAnywhere(): array
    {
        $counts = Product::query()
            ->where('is_available', true)
            ->where('is_preorder', false)
            ->whereIn('storefront_visibility', [StoreCategory::VISIBLE_GLOBALLY, StoreCategory::VISIBLE_IN_REGION])
            ->selectRaw('store_category, count(*) as total')
            ->groupBy('store_category')
            ->pluck('total', 'store_category')
            ->all();

        return collect(StoreCategory::keys())
            ->mapWithKeys(fn (string $key) => [$key => (int) ($counts[$key] ?? 0)])
            ->all();
    }

    /**
     * How many products sit in each category for this visitor.
     *
     * One grouped query rather than one per category: the navigation shows all eight
     * on every page, and eight counts against a fifty thousand row table on every
     * request is the sort of thing that only shows up under load.
     *
     * @return array<string, int>
     */
    public function categoryCounts(?string $region): array
    {
        $counts = $this->visibleTo($region)
            ->reorder()
            ->selectRaw('store_category, count(*) as total')
            ->groupBy('store_category')
            ->pluck('total', 'store_category')
            ->all();

        // Every category appears, including empty ones, so the navigation does not
        // silently change shape as stock moves.
        return collect(StoreCategory::keys())
            ->mapWithKeys(fn (string $key) => [$key => (int) ($counts[$key] ?? 0)])
            ->all();
    }

    /**
     * Regions the shop can actually serve, named in full.
     *
     * Built from the catalogue rather than a fixed list, so the selector never offers
     * a country with nothing behind it. Cached briefly: it changes only when a sync
     * brings in stock from somewhere new, and it is read on every page.
     *
     * @return array<string, string> code => country name
     */
    public function availableRegions(): array
    {
        return \Illuminate\Support\Facades\Cache::remember('storefront:regions', now()->addMinutes(30), function () {
            $codes = Product::query()
                ->whereNotNull('region_code')
                ->whereIn('storefront_visibility', [StoreCategory::VISIBLE_IN_REGION])
                ->distinct()
                ->pluck('region_code');

            return \App\Services\Catalog\Regions::availableFor($codes);
        });
    }

    /**
     * Recently released titles.
     *
     * Ordered by release date where a supplier gave one, and by when we first saw the
     * product where they did not — which is the honest fallback: a product that
     * appeared in the catalogue this week is new to the shop whether or not anyone
     * told us when it launched.
     */
    public function newReleases(?string $region, int $perPage = 24): LengthAwarePaginator
    {
        return $this->visibleTo($region)
            ->reorder()
            ->orderByRaw('coalesce(release_date, date(created_at)) desc')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * The picker: everything, narrowed down as a shopper types.
     *
     * The client's framing was "browse over 10,000 items using our picker", so it
     * searches the whole visible catalogue rather than one category, and filters
     * stack rather than replace each other.
     */
    public function pick(?string $region, array $filters, int $perPage = 40): LengthAwarePaginator
    {
        $term = trim((string) ($filters['q'] ?? ''));

        return $this->visibleTo($region)
            ->when($term !== '', fn (Builder $q) => $q->where(function (Builder $inner) use ($term) {
                $inner->where('name', 'like', '%'.$term.'%')
                    ->orWhere('brand_name', 'like', '%'.$term.'%')
                    ->orWhere('publisher', 'like', '%'.$term.'%');
            }))
            ->when(! empty($filters['category']), fn (Builder $q) => $q->where('store_category', $filters['category']))
            ->when(! empty($filters['platform']), fn (Builder $q) => $q->where('platform', $filters['platform']))
            ->when(! empty($filters['region']), fn (Builder $q) => $q->where('region_code', $filters['region']))
            ->orderBy('name')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * The cheapest things in the vault, for shoppers who lead with price.
     *
     * Ordered on the supplier's cost rather than the sell price, because the sell
     * price is worked out per product from the markup rules and is not a column to
     * sort on. The two run in the same direction, so cheapest by cost is cheapest on
     * the shelf.
     *
     * A ceiling is applied against cost with the markup divided back out. That makes
     * the band generous rather than exact, so the caller checks the real price of
     * what comes back before showing it under a heading that promises a maximum.
     */
    public function budget(?string $region, array $filters, int $perPage = 40): LengthAwarePaginator
    {
        $ceiling = isset($filters['under']) ? (float) $filters['under'] : null;

        /*
         * The ceiling is on the sell price, and the query has only the cost, so the
         * markup is divided back out of it. The *highest* markup in use is used, not
         * the default: dividing by a smaller one lets products through that end up
         * priced above the ceiling.
         *
         * Filtering afterwards was tried and is worse. It leaves whole pages empty
         * while the pager still counts them, because the rows are dropped after the
         * database has already sliced them.
         */
        $costCeiling = null;

        if ($ceiling !== null && $ceiling > 0) {
            $highestMarkup = (float) (\App\Models\MarkupRule::max('markup_percentage') ?: 0);
            $highestMarkup = max($highestMarkup, 20.0);

            $costCeiling = $ceiling / (1 + ($highestMarkup / 100));
        }

        return $this->visibleTo($region)
            ->when(! empty($filters['category']), fn (Builder $q) => $q->where('store_category', $filters['category']))
            ->when(
                $costCeiling !== null,
                fn (Builder $q) => $q->where('price_amount', '<=', $costCeiling)
            )
            ->where('price_amount', '>', 0)
            ->reorder()
            ->orderBy('price_amount')
            ->paginate($perPage)
            ->withQueryString();
    }

    /** Platforms the shop actually has stock on, for the picker. */
    public function availablePlatforms(?string $region): array
    {
        return $this->visibleTo($region)
            ->reorder()
            ->whereNotNull('platform')
            ->distinct()
            ->orderBy('platform')
            ->pluck('platform')
            ->all();
    }

    /** A few products worth putting on the home page. */
    public function featured(?string $region, int $limit = 8)
    {
        return $this->visibleTo($region)
            ->inRandomOrder()
            ->limit($limit)
            ->get();
    }

    /** Other products in the same category, for a product page. */
    public function related(Product $product, ?string $region, int $limit = 4)
    {
        return $this->visibleTo($region)
            ->where('store_category', $product->store_category)
            ->where('id', '!=', $product->id)
            ->limit($limit)
            ->get();
    }
}
