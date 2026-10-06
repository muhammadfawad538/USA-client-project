<?php

namespace App\Console\Commands;

use App\Jobs\ProcessG2GProductsSync;
use App\Models\G2GBrand;
use App\Models\G2GCategory;
use Illuminate\Console\Command;

class G2GSyncProducts extends Command
{
    protected $signature = 'g2g:sync-products
                            {--brand=* : Only these brand names, matched loosely. Repeatable}
                            {--only-mapped : Only brands our own catalogue actually sells}
                            {--by-category : Fan out across categories as well. Rarely needed, see below}
                            {--discover-by-category : Walk every real category directly, no brand at all. See below}
                            {--limit=0 : Stop after dispatching this many jobs, 0 for no limit}
                            {--dry-run : Report how many jobs would be dispatched and queue nothing}';

    protected $description = 'Dispatch G2G product sync jobs per brand and category';

    /**
     * Category-based discovery: one job per real category, brand left blank.
     *
     * The brand-based dispatch below can only ever reach a brand already present
     * in g2g_brands -- and G2G's own /v2/brands stops at 1,000 brands per service
     * (see ProcessG2GBrandsSync::API_BRAND_CAP), so anything past that point is
     * never dispatched no matter how often this command runs. Google Play is the
     * concrete case found: it sits past that cap on its service, so it is never
     * synced by brand -- but /v2/products accepts a category_id with no brand_id
     * at all, and returns every brand's products in that category regardless of
     * the cap, since it isn't enumerating brands. ProcessG2GProductsSync reads
     * each product's own brand_id/brand_name from the response for this reason
     * (see its handle()), so a category walk backfills g2g_brands for whatever
     * it discovers there too, generically -- nothing here names a brand.
     *
     * Bounded by the category count itself: there are only a couple of dozen
     * real (non-virtual) categories, so this is a couple of dozen dispatches
     * regardless of --limit, cheap next to the thousands a brand-based run can
     * reach. Complements the brand-based sync below; does not replace it -- a
     * brand already reachable by listing is still found fastest that way.
     */
    private function dispatchCategoryDiscovery(bool $dryRun, int $limit): int
    {
        $categories = \App\Models\G2GCategory::where('category_id', 'NOT LIKE', 'virtual_%')->get();
        $dispatched = 0;

        foreach ($categories as $category) {
            if ($limit > 0 && $dispatched >= $limit) {
                break;
            }

            $serviceId  = trim((string) $category->service_id);
            $categoryId = trim((string) $category->category_id);

            if ($serviceId === '' || $categoryId === '') {
                continue;
            }

            if (! $dryRun) {
                ProcessG2GProductsSync::dispatch($serviceId, '', 'Category Discovery', $categoryId);
            }

            $dispatched++;
        }

        $this->info(sprintf(
            '%s %d categor%s discovery job(s).',
            $dryRun ? 'Would dispatch' : 'Dispatched',
            $dispatched,
            $dispatched === 1 ? 'y' : 'ies'
        ));

        return self::SUCCESS;
    }

    public function handle(): int
    {
        $limit  = max(0, (int) $this->option('limit'));
        $dryRun = (bool) $this->option('dry-run');

        if ($this->option('discover-by-category')) {
            return $this->dispatchCategoryDiscovery($dryRun, $limit);
        }

        /*
         * Categories are loaded once and grouped by service.
         *
         * They used to be queried inside the brand loop, which is one query per
         * brand — over three thousand of them — and it exhausted PHP's memory limit
         * partway through, leaving a half-dispatched queue behind. There are only a
         * couple of dozen categories, so holding them all costs nothing.
         */
        $categoriesByService = G2GCategory::all()->groupBy('service_id');

        $brands = G2GBrand::query();

        // Scoping matters more than it looks. The unscoped run dispatches one job
        // per brand-and-category pair, which is over ten thousand G2G API calls —
        // more than a day's request budget spent before anything is listed.
        if ($only = array_filter((array) $this->option('brand'))) {
            $brands->where(function ($q) use ($only) {
                foreach ($only as $name) {
                    $q->orWhere('brand_name', 'LIKE', '%'.$name.'%');
                }
            });
        }

        if ($this->option('only-mapped')) {
            $ours = \App\Models\Product::query()
                ->whereNotNull('brand_slug')
                ->distinct()
                ->pluck('brand_slug')
                ->filter()
                ->all();

            if ($ours === []) {
                $this->warn('No brands in our own catalogue to match against.');

                return self::SUCCESS;
            }

            $brands->where(function ($q) use ($ours) {
                foreach ($ours as $slug) {
                    $q->orWhere('brand_name', 'LIKE', '%'.str_replace('-', ' ', $slug).'%');
                }
            });
        }

        $dispatched = 0;
        $stopped    = false;

        $brands->chunkById(200, function ($chunk) use ($categoriesByService, $limit, $dryRun, &$dispatched, &$stopped) {
            foreach ($chunk as $brand) {
                $serviceId = trim((string) $brand->service_id);
                $brandId   = trim((string) $brand->brand_id);

                if ($serviceId === '' || $brandId === '') {
                    continue;
                }

                /*
                 * One call per brand, with no category.
                 *
                 * G2G returns a brand's full product list from the service and brand
                 * alone; naming a category narrows it but adds nothing. Crossing
                 * every brand with every category on its service therefore multiplied
                 * the request count by up to eighteen and returned the same products
                 * — 19,643 calls where 3,068 do the job, most of them landing on
                 * combinations that exist only in the cross product and return
                 * nothing at all.
                 *
                 * --by-category keeps the old behaviour for the rare case where a
                 * brand's list is genuinely truncated and needs narrowing.
                 */
                $targets = [null];

                if ($this->option('by-category')) {
                    $categories = $categoriesByService->get($serviceId, collect());
                    $targets    = $categories->isEmpty() ? [null] : $categories->pluck('category_id')->all();
                }

                foreach ($targets as $categoryId) {
                    if ($limit > 0 && $dispatched >= $limit) {
                        $stopped = true;

                        return false;
                    }

                    if (! $dryRun) {
                        ProcessG2GProductsSync::dispatch(
                            $serviceId,
                            $brandId,
                            trim((string) ($brand->brand_name ?? 'Unknown')),
                            $categoryId
                        );
                    }

                    $dispatched++;
                }
            }

            return true;
        });

        // Per-job progress used to be printed for every dispatch. At this volume the
        // output itself was part of the memory problem, and it buried the one number
        // that matters.
        $this->info(sprintf(
            '%s %d job(s)%s.',
            $dryRun ? 'Would dispatch' : 'Dispatched',
            $dispatched,
            $stopped ? ' (stopped at the limit)' : ''
        ));

        if ($dispatched > 1000 && ! $dryRun) {
            $this->warn(sprintf(
                'That is %d G2G API calls. Check it against the account request limit before running the queue.',
                $dispatched
            ));
        }

        return self::SUCCESS;
    }
}
