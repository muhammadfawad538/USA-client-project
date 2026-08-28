<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\Catalog\MediaRequirements;
use App\Services\Catalog\StoreCategory;
use Illuminate\Console\Command;

/**
 * How much of the catalogue is fit to show, and what the rest is missing.
 *
 * The client's standard is every product carrying imagery, video and a real
 * description. The suppliers cover part of that; the rest is press kits and assets
 * the client sources. This is the list that work runs off.
 *
 * Reported per category because the requirements differ per category, and because
 * "6,000 products need images" is not something anyone can act on, whereas "every
 * gift card is missing a description" is.
 */
class AuditProductMediaCommand extends Command
{
    protected $signature = 'catalog:audit-media
                            {--category= : Only this storefront category}
                            {--storefront : Only products the storefront would show}';

    protected $description = 'Report which products are ready to show and what the rest still need';

    public function handle(): int
    {
        $query = Product::query()
            ->whereNotNull('store_category')
            ->when($this->option('category'), fn ($q, $c) => $q->where('store_category', $c))
            ->when($this->option('storefront'), fn ($q) => $q->whereIn('storefront_visibility', [
                StoreCategory::VISIBLE_GLOBALLY,
                StoreCategory::VISIBLE_IN_REGION,
            ]));

        $total = (clone $query)->count();

        if ($total === 0) {
            $this->info('Nothing to audit.');

            return self::SUCCESS;
        }

        $this->info('Auditing '.number_format($total).' products.');

        $byCategory = [];
        $gapCounts  = [];
        $bar        = $this->output->createProgressBar($total);

        $query->chunkById(500, function ($products) use (&$byCategory, &$gapCounts, $bar) {
            foreach ($products as $product) {
                $status = MediaRequirements::refresh($product);
                $key    = $product->store_category;

                $byCategory[$key][$status] = ($byCategory[$key][$status] ?? 0) + 1;

                foreach (MediaRequirements::gapsFor($product) as $gap) {
                    $gapCounts[$gap] = ($gapCounts[$gap] ?? 0) + 1;
                }

                $bar->advance();
            }
        });

        $bar->finish();
        $this->newLine(2);

        $this->line(sprintf('  %-22s %8s %8s %8s', 'category', 'ready', 'partial', 'none'));

        foreach ($byCategory as $category => $counts) {
            $this->line(sprintf(
                '  %-22s %8d %8d %8d',
                StoreCategory::label($category),
                $counts[MediaRequirements::READY] ?? 0,
                $counts[MediaRequirements::PARTIAL] ?? 0,
                $counts[MediaRequirements::MISSING] ?? 0,
            ));
        }

        $this->newLine();
        $this->line('What is missing across the catalogue:');

        arsort($gapCounts);

        foreach ($gapCounts as $gap => $count) {
            $this->line(sprintf('  %-16s %s products', $gap, number_format($count)));
        }

        $ready = collect($byCategory)->sum(fn ($c) => $c[MediaRequirements::READY] ?? 0);

        $this->newLine();
        $this->info(sprintf(
            '%s of %s products are ready to show (%s%%).',
            number_format($ready),
            number_format($total),
            $total > 0 ? number_format($ready / $total * 100, 1) : '0',
        ));

        return self::SUCCESS;
    }
}
