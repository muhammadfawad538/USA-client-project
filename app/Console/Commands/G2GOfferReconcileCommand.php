<?php

namespace App\Console\Commands;

use App\Models\G2GOffer;
use App\Services\G2GService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

class G2GOfferReconcileCommand extends Command
{
    protected $signature = 'g2g:reconcile
                            {--limit=10 : Maximum number of IDs to print per list}
                            {--page-size=40 : Page size for G2G API pagination}';

    protected $description = 'Report counts and ID diffs between local offers and G2G offers';

    public function handle(G2GService $g2gService): int
    {
        $limit = (int) $this->option('limit');
        $pageSize = (int) $this->option('page-size');

        // 1. Count local offers per service_id
        $localCounts = G2GOffer::select('service_id')
            ->selectRaw('COUNT(*) as cnt')
            ->groupBy('service_id')
            ->get()
            ->keyBy('service_id')
            ->map(fn($row) => $row->cnt);

        // 2. Fetch all offers from G2G (same pagination as ProcessG2GOffersSync)
        $page = 1;
        $hasMore = true;
        $fetchFailed = false;
        $g2gOfferIds = new Collection();

        do {
            try {
                $response = $g2gService->offers($page, $pageSize);
            } catch (\Throwable $e) {
                $this->error("G2G API error on page {$page}: " . $e->getMessage());
                $fetchFailed = true;
                break;
            }

            if (!isset($response['payload']['results']) || !is_array($response['payload']['results'])) {
                $this->error("Unexpected G2G response format on page {$page}");
                $fetchFailed = true;
                break;
            }

            $offers = $response['payload']['results'];
            foreach ($offers as $offer) {
                if (!empty($offer['offer_id'])) {
                    $g2gOfferIds->push($offer['offer_id']);
                }
            }

            if (count($offers) < $pageSize) {
                $hasMore = false;
            } else {
                $page++;
            }

            // Safety cap to avoid infinite loops
            if ($page > 1000) {
                $this->warn('Reached page safety limit (1000 pages)');
                break;
            }
        } while ($hasMore);

        if ($fetchFailed) {
            $this->error('INCOMPLETE - do not trust the diff');
            return 1;
        }

        // 3. Print local counts per service_id
        $this->line('Local offers per service_id:');
        foreach ($localCounts as $serviceId => $count) {
            $this->line("  {$serviceId}: {$count}");
        }
        $this->line('  Total: ' . $localCounts->sum());

        // 4. Print G2G offers fetched
        $this->line('');
        $this->line('G2G offers fetched: ' . $g2gOfferIds->count());

        // 5. Local offer IDs
        $localOfferIds = G2GOffer::pluck('offer_id')->toArray();
        $localOfferIdsCollection = Collection::make($localOfferIds);

        // 6. Local-only (orphans)
        $orphanIds = $localOfferIdsCollection->diff($g2gOfferIds);
        $this->line('');
        $this->line('Local-only offer IDs (orphans): ' . $orphanIds->count());
        if ($orphanIds->count() > 0) {
            $orphanIds->take($limit)->each(function ($id) {
                $this->line("  {$id}");
            });
            if ($orphanIds->count() > $limit) {
                $this->line("  ... and " . ($orphanIds->count() - $limit) . " more");
            }
        }

        // 7. G2G-only offer IDs
        $g2gOnlyIds = $g2gOfferIds->diff($localOfferIdsCollection);
        $this->line('');
        $this->line('G2G-only offer IDs: ' . $g2gOnlyIds->count());
        if ($g2gOnlyIds->count() > 0) {
            $g2gOnlyIds->take($limit)->each(function ($id) {
                $this->line("  {$id}");
            });
            if ($g2gOnlyIds->count() > $limit) {
                $this->line("  ... and " . ($g2gOnlyIds->count() - $limit) . " more");
            }
        }

        // 8. Totals
        $this->line('');
        $this->line('Totals:');
        $this->line("  Local offers: " . $localCounts->sum());
        $this->line("  G2G offers fetched: " . $g2gOfferIds->count());
        $this->line("  Local-only (orphans): " . $orphanIds->count());
        $this->line("  G2G-only: " . $g2gOnlyIds->count());

        return 0;
    }
}