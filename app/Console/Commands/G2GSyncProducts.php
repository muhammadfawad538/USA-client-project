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
                            {--limit=0 : Stop after dispatching this many jobs, 0 for no limit}
                            {--dry-run : Report how many jobs would be dispatched and queue nothing}';

    protected $description = 'Dispatch G2G product sync jobs per brand and category';

    public function handle(): int
    {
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

        $limit      = max(0, (int) $this->option('limit'));
        $dryRun     = (bool) $this->option('dry-run');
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
