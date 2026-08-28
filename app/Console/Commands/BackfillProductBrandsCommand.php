<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\Catalog\StoreCategory;
use Illuminate\Console\Command;

/**
 * Give cards the brand their own name states.
 *
 * Suppliers send a brand for some products and nothing for others, so the products
 * screen showed a dash for around ten thousand rows and the client asked what was
 * missing. For a card the brand is not a guess: "Steam Gift Card 10 EUR" is Steam
 * credit and says so, and only brands already known to the system are matched.
 *
 * Games are deliberately left alone. A game's brand is its publisher, and
 * "Risk of Rain 2 Steam Key" is not a Steam product, it is a game delivered through
 * Steam. Naming the wrong company is worse than naming none.
 */
class BackfillProductBrandsCommand extends Command
{
    protected $signature = 'catalog:backfill-brands {--dry-run : Report what would change and write nothing}';

    protected $description = 'Fill in the brand for cards that state one in their name';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $missing = Product::query()
            ->where(fn ($q) => $q->whereNull('brand_name')->orWhere('brand_name', ''))
            ->whereIn('store_category', [
                StoreCategory::GIFT_CARDS,
                StoreCategory::GAMING_GIFT_CARDS,
                StoreCategory::PAYMENT_CARDS,
                StoreCategory::TELECOMMUNICATIONS,
            ]);

        $total = $missing->clone()->count();
        $this->info($total.' card(s) have no brand. Reading it from their names.');
        $this->newLine();

        $filled = 0;
        $shown = 0;

        $missing->clone()->chunkById(500, function ($products) use (&$filled, &$shown, $dryRun) {
            foreach ($products as $product) {
                $brand = StoreCategory::brandFrom($product->name, $product->store_category);

                if ($brand === null) {
                    continue;
                }

                if ($shown < 6) {
                    $this->line(sprintf('  %-52s -> %s', substr($product->name, 0, 50), $brand));
                    $shown++;
                }

                if (! $dryRun) {
                    $product->timestamps = false;
                    $product->forceFill(['brand_slug' => $brand, 'brand_name' => $brand])->save();
                }

                $filled++;
            }
        });

        $this->newLine();
        $this->info(($dryRun ? 'Would fill ' : 'Filled ').$filled.' of '.$total.'.');

        if ($total > $filled) {
            $this->comment(($total - $filled).' name no brand we recognise, so they are left blank rather than guessed.');
        }

        return self::SUCCESS;
    }
}
