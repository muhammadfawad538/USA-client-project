<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\Catalog\StoreCategory;
use App\Services\Suppliers\Data\SupplierProductData;
use Illuminate\Console\Command;

/**
 * Put every catalogue product into one of the seven storefront categories.
 *
 * New products are classified as they are imported. This is for everything that came
 * in before the rules existed, and for re-running after a rule changes: the client
 * expects to be able to move the line between, say, gaming gift cards and gift cards
 * without a re-import of fifty thousand products.
 *
 * Only the storefront's own columns are touched. The supplier's wording in
 * `products.category` is left exactly as it arrived.
 */
class ClassifyProductsCommand extends Command
{
    protected $signature = 'catalog:classify
                            {--fresh : Re-classify products that already have a category}
                            {--dry-run : Report what would change without writing}';

    protected $description = 'Assign the seven storefront categories and apply their sync rules';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $query = Product::query()->orderBy('id');

        if (! $this->option('fresh')) {
            $query->whereNull('store_category');
        }

        $total = (clone $query)->count();

        if ($total === 0) {
            $this->info('Nothing to classify.');

            return self::SUCCESS;
        }

        $this->info(($dryRun ? 'Would classify ' : 'Classifying ').$total.' products.');

        $counts       = array_fill_keys(StoreCategory::keys(), 0);
        $visibilities = [];
        $bar          = $this->output->createProgressBar($total);

        $query->chunkById(500, function ($products) use (&$counts, &$visibilities, $dryRun, $bar) {
            foreach ($products as $product) {
                $category = StoreCategory::classify($this->asSupplierData($product));
                [$visibility, $note] = StoreCategory::storefrontVisibility($category, $product->region_code, $product->brand_name ?: $product->name);

                $counts[$category]++;
                $visibilities[$visibility] = ($visibilities[$visibility] ?? 0) + 1;

                if (! $dryRun) {
                    // Saved without touching timestamps: this is a reclassification,
                    // not a change to the product, and updated_at is what the sync
                    // reports read to decide what is stale.
                    $product->timestamps = false;
                    $product->forceFill([
                        'store_category'        => $category,
                        'storefront_visibility' => $visibility,
                        'storefront_note'       => $note,
                    ])->save();
                }

                $bar->advance();
            }
        });

        $bar->finish();
        $this->newLine(2);

        foreach ($counts as $key => $count) {
            $this->line(sprintf('  %-20s %6d   %s', StoreCategory::label($key), $count, StoreCategory::all()[$key]['rule']));
        }

        $this->newLine();
        $this->line('Storefront visibility (marketplaces are unrestricted):');
        $this->line(sprintf('  shown to everyone   %6d', $visibilities[StoreCategory::VISIBLE_GLOBALLY] ?? 0));
        $this->line(sprintf('  shown in region     %6d', $visibilities[StoreCategory::VISIBLE_IN_REGION] ?? 0));
        $this->warn(sprintf('  held off storefront %6d   (region unstated, or region-locked in a worldwide-only category)', $visibilities[StoreCategory::HIDDEN] ?? 0));

        return self::SUCCESS;
    }

    /**
     * A stored product in the shape the classifier reads.
     *
     * The classifier takes supplier data so that import and backfill cannot drift
     * into two different answers for the same product.
     */
    private function asSupplierData(Product $product): SupplierProductData
    {
        return new SupplierProductData(
            supplierSku: (string) $product->id,
            name: (string) $product->name,
            costPrice: (float) ($product->price_amount ?? 0),
            currency: $product->price_currency,
            productType: $product->product_type ?? $product->category,
            region: $product->region_code,
            platform: $product->platform,
            brand: $product->brand_name ?? $product->brand_slug,
        );
    }
}
