<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\Catalog\ImageOrientation;
use Illuminate\Console\Command;

/**
 * One-off catch-up for card_image_url on products that existed before that
 * column did, or whose last sync ran before ImageOrientation was wired into
 * SyncSupplierCatalogJob. Ordinary syncs keep filling it in on their own —
 * this just closes the gap for everything already in the catalogue.
 */
class BackfillCardImagesCommand extends Command
{
    protected $signature = 'catalog:backfill-card-images
        {--category= : Only products in this store_category (e.g. game_keys)}
        {--brand= : Only products whose brand_name contains this (e.g. Steam)}';
    protected $description = 'Backfill products.card_image_url from image_url/gallery/description for every existing product';

    public function handle(): int
    {
        $category = $this->option('category');
        $brand    = $this->option('brand');

        $scope = function ($query) use ($category, $brand) {
            $query->where(function ($q) {
                $q->whereNotNull('image_url')->orWhereNotNull('gallery');
            });

            // Scoping flags so this can be run fast against just the
            // shelves/brands a specific feature (e.g. the vault banner)
            // needs, rather than waiting on a full-catalogue pass — every
            // image candidate here is measured over HTTP (see
            // ImageOrientation), so a full run against a large catalogue
            // can take a while.
            if ($category !== null) {
                $query->where('store_category', $category);
            }

            if ($brand !== null) {
                $query->where('brand_name', 'like', "%{$brand}%");
            }
        };

        $total = Product::query()->where($scope)->count();

        if ($total === 0) {
            $this->info('No matching products with any image data — nothing to backfill.');

            return self::SUCCESS;
        }

        $this->info("Scanning {$total} product(s) with image data...");

        $bar     = $this->output->createProgressBar($total);
        $updated = 0;
        $checked = 0;

        Product::query()
            ->where($scope)
            ->select(['id', 'image_url', 'gallery', 'description', 'card_image_url'])
            ->chunkById(200, function ($products) use (&$updated, &$checked, $bar) {
                foreach ($products as $product) {
                    $checked++;
                    $bar->advance();

                    $candidates = array_merge(
                        [$product->image_url],
                        $product->gallery ?? [],
                        $this->imagesFromDescription($product->description)
                    );

                    $landscape = ImageOrientation::firstLandscape(array_filter($candidates));

                    // Same rule SyncSupplierCatalogJob uses: no point storing an
                    // override that's identical to image_url, since the accessor
                    // already falls back to it.
                    $resolved = ($landscape === $product->image_url) ? null : $landscape;

                    // Compared against the raw column, not the card_image_url
                    // accessor: the accessor falls back to image_url whenever the
                    // column itself is null, so comparing against it made this
                    // condition true for almost every product and reported a
                    // write (of null over null, for most of them) as an update.
                    if ($resolved !== $product->getRawOriginal('card_image_url')) {
                        $product->forceFill(['card_image_url' => $resolved])->saveQuietly();
                        $updated++;
                    }
                }
            });

        $bar->finish();
        $this->newLine(2);

        $this->info("Checked {$checked} product(s). Updated card_image_url on {$updated} record(s).");

        return self::SUCCESS;
    }

    /**
     * Bare or <img src="..."> URLs inside a product's free-text description.
     * No product in this catalogue currently has one (descriptions are plain
     * supplier text, verified against the live DB before writing this), but
     * a supplier that starts sending HTML/markdown descriptions with inline
     * art should be picked up here without further changes.
     *
     * @return array<int, string>
     */
    private function imagesFromDescription(?string $description): array
    {
        if ($description === null || trim($description) === '') {
            return [];
        }

        $urls = [];

        if (preg_match_all('/<img[^>]+src=["\']([^"\']+)["\']/i', $description, $matches)) {
            $urls = array_merge($urls, $matches[1]);
        }

        if (preg_match_all('/https?:\/\/\S+\.(?:jpe?g|png|gif|webp)/i', $description, $matches)) {
            $urls = array_merge($urls, $matches[0]);
        }

        return array_values(array_unique($urls));
    }
}
