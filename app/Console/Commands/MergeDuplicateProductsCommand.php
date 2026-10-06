<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Models\SupplierProductOffer;
use App\Services\Catalog\Regions;
use App\Services\Catalog\StoreCategory;
use Illuminate\Console\Command;

/**
 * Merge product rows that the old, unnormalized brand key left duplicated.
 *
 * Before SyncSupplierCatalogJob started using StoreCategory::brandFrom() to build
 * a card's identity, a product's unified_key was built from whatever free-text
 * brand string a supplier happened to send. "Roblox" and "Roblox Card" collided on
 * nothing, so the same brand, category, region, platform and face value ended up
 * on two separate rows, each with its own storefront card.
 *
 * This finds those groups by the same canonical brand the fixed import now keys
 * on, keeps one row per group, moves every SupplierProductOffer onto it, and
 * soft-deletes the rest. Nothing here touches titled products (game keys,
 * software): those are identified by title, not brand, and brandFrom() only
 * resolves card-like categories in the first place.
 */
class MergeDuplicateProductsCommand extends Command
{
    protected $signature = 'catalog:merge-duplicates {--dry-run : Report what would be merged without writing}';

    protected $description = 'Merge product rows that duplicate the same card under different supplier brand text';

    private const CARD_CATEGORIES = [
        StoreCategory::GIFT_CARDS,
        StoreCategory::GAMING_GIFT_CARDS,
        StoreCategory::PAYMENT_CARDS,
        StoreCategory::TELECOMMUNICATIONS,
    ];

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $groups = [];

        Product::query()
            ->whereIn('store_category', self::CARD_CATEGORIES)
            ->withCount('supplierOffers')
            ->select(['id', 'name', 'store_category', 'region_code', 'platform', 'face_value_amount', 'face_value_currency', 'is_edited', 'created_at'])
            ->orderBy('id')
            ->chunkById(1000, function ($products) use (&$groups) {
                foreach ($products as $product) {
                    $brand = StoreCategory::brandFrom($product->name, $product->store_category);

                    // Nothing we recognise as a brand, so there is no canonical
                    // key to group it under. Left alone rather than guessed.
                    if ($brand === null) {
                        continue;
                    }

                    /*
                     * brandFrom() matches by substring, not by word: "apple" is a
                     * known brand, and str_contains() found it inside "Applebee's
                     * 25 USD" too. A whole-word check here is what tells the two
                     * apart, since the first dry run merged Applebee's cards into
                     * Apple's.
                     */
                    if (! preg_match('/\b'.preg_quote($brand, '/').'\b/i', (string) $product->name)) {
                        continue;
                    }

                    $groups[$this->groupKey($brand, $this->residualFor($brand, $product), $product)][] = $product;
                }
            });

        $duplicateGroups = array_filter($groups, fn (array $rows) => count($rows) > 1);

        if (empty($duplicateGroups)) {
            $this->info('No duplicate products found under the canonical brand.');

            return self::SUCCESS;
        }

        $mergedGroups    = 0;
        $mergedOffers    = 0;
        $removedProducts = 0;
        $examples        = [];

        foreach ($duplicateGroups as $rows) {
            // Keep the row a person has curated; failing that, the one already
            // carrying the most supplier offers; failing that, the oldest — the
            // row most likely to already hold the product's own order history.
            usort($rows, function ($a, $b) {
                if ($a->is_edited !== $b->is_edited) {
                    return $b->is_edited <=> $a->is_edited;
                }

                if ($a->supplier_offers_count !== $b->supplier_offers_count) {
                    return $b->supplier_offers_count <=> $a->supplier_offers_count;
                }

                return strcmp((string) $a->created_at, (string) $b->created_at);
            });

            $primary    = array_shift($rows);
            $duplicates = $rows;

            if (count($examples) < 10) {
                $examples[] = sprintf(
                    '  KEEP  %s  [id %d, %d offer(s)]',
                    substr($primary->name, 0, 60),
                    $primary->id,
                    $primary->supplier_offers_count
                );

                foreach ($duplicates as $duplicate) {
                    $examples[] = sprintf(
                        '  MERGE %s  [id %d, %d offer(s)]',
                        substr($duplicate->name, 0, 60),
                        $duplicate->id,
                        $duplicate->supplier_offers_count
                    );
                }
            }

            foreach ($duplicates as $duplicate) {
                $mergedOffers += $duplicate->supplier_offers_count;

                if (! $dryRun) {
                    SupplierProductOffer::where('product_id', $duplicate->id)
                        ->update(['product_id' => $primary->id]);

                    Product::whereKey($duplicate->id)->delete();
                }

                $removedProducts++;
            }

            $mergedGroups++;
        }

        $this->newLine();

        foreach ($examples as $line) {
            $this->line($line);
        }

        $this->newLine();
        $this->info(sprintf(
            '%s %d group(s), moving %d offer(s) and %s %d duplicate product row(s).',
            $dryRun ? 'Would merge' : 'Merged',
            $mergedGroups,
            $mergedOffers,
            $dryRun ? 'would remove' : 'removed',
            $removedProducts
        ));

        if ($dryRun) {
            $this->newLine();
            $this->comment('Dry run. Nothing written. Re-run without --dry-run to apply.');
        }

        return self::SUCCESS;
    }

    /**
     * The same shape as Product::keyFor(), with the category and residual name
     * folded in as extra safety boundaries: two products only merge when they
     * already agree on category as well as brand, region, platform and face
     * value, and have nothing left over once the brand is stripped out.
     * unified_key itself does not carry category for card-like products, but
     * requiring it here means a payment card and a gift card that happen to
     * share brand text and denomination are never merged into one another by
     * mistake.
     */
    private function groupKey(string $brand, string $residual, Product $product): string
    {
        return implode('|', [
            $brand,
            $product->store_category,
            $product->region_code ?: 'ANY',
            $product->platform ?: 'ANY',
            $product->face_value_amount !== null ? number_format((float) $product->face_value_amount, 2, '.', '') : 'VAR',
            $product->face_value_currency ? strtoupper($product->face_value_currency) : 'ANY',
            $residual,
        ]);
    }

    /**
     * What is left of the product's name once the brand, the region, the face
     * value and generic packaging words are stripped out.
     *
     * Rewarble sells dozens of different services under one brand — "Rewarble
     * Chaturbate", "Rewarble Discord", "Rewarble OnlyFans" — and brandFrom()
     * reduces every one of them to "rewarble", which the first dry run showed
     * merging nineteen unrelated products into one. The service name is what
     * actually identifies the card, so it has to survive brand-matching as part
     * of the group key rather than being discarded as noise. Two rows only
     * merge when nothing distinguishing is left over on either side.
     */
    private function residualFor(string $brand, Product $product): string
    {
        $value = strtolower(trim((string) $product->name));

        $value = preg_replace('/\b'.preg_quote($brand, '/').'\b/', ' ', $value);

        // Packaging and delivery wording, not identity.
        $value = preg_replace('/\b(gift ?card|game ?card|e-?gift|voucher|top ?up|card|key)\b/i', ' ', $value);

        /*
         * The face value, in whatever form the supplier wrote it — but only
         * once it is safe to. Plenty of rows carry no face_value_amount at all
         * (Steam and PSN cards in this catalogue among them), which meant "5
         * USD" and "50 USD" collapsed to the same group key and then had their
         * one remaining distinguishing digit stripped here too. Digits are only
         * noise when the structured field has already captured the amount.
         */
        if ($product->face_value_amount !== null) {
            $value = preg_replace('/\b\d+(\.\d+)?\b/', ' ', $value);
        }

        if ($product->face_value_currency) {
            $value = preg_replace('/\b'.preg_quote(strtolower($product->face_value_currency), '/').'\b/', ' ', $value);
        }

        // The region's spelled-out name, the way Product::normaliseTitle()
        // strips it for titled products: region_code already carries this, so
        // "UNITED STATES" left in the title is the same noise "US" would be.
        if ($product->region_code && ! Regions::isWorldwide($product->region_code)) {
            $name = strtolower(Regions::name($product->region_code));

            if ($name !== '') {
                $value = str_ireplace($name, ' ', $value);
            }
        }

        $value = preg_replace('/[^a-z0-9]+/', ' ', $value);

        return trim(preg_replace('/\s+/', ' ', $value));
    }
}
