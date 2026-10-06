<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\Catalog\ProductTagger;
use Illuminate\Console\Command;

/**
 * One-off pass to give the Vault Finder banner tags on the catalogue that was
 * imported before ProductTagger existed. New rows get tagged as they're synced
 * (see SyncSupplierCatalogJob); this is only for what's already in the table.
 */
class BackfillProductTagsCommand extends Command
{
    protected $signature = 'catalog:tag
                            {--fresh : Re-tag products that already have tags}';

    protected $description = 'Assign Vault Finder Platform/Type tags to products';

    public function handle(): int
    {
        $query = Product::query()->orderBy('id');

        if (! $this->option('fresh')) {
            $query->whereNull('tags');
        }

        $total = (clone $query)->count();

        if ($total === 0) {
            $this->info('Nothing to tag.');

            return self::SUCCESS;
        }

        $this->info('Tagging '.$total.' products.');

        $bar = $this->output->createProgressBar($total);

        $query->chunkById(500, function ($products) use ($bar) {
            foreach ($products as $product) {
                $product->forceFill(['tags' => ProductTagger::tagsFor($product)])->saveQuietly();
                $bar->advance();
            }
        });

        $bar->finish();
        $this->newLine();

        return self::SUCCESS;
    }
}
