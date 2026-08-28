<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\Catalog\Regions;
use Illuminate\Console\Command;

/**
 * Repair products a supplier called worldwide that its own title says are not.
 *
 * Keybin returns `region.code` of GLOBAL or ROW for cards locked to one country:
 * "Intersport Gift Card 20 EUR - Intersport Key - SLOVENIA" arrives as ROW. The
 * connector now reads the title when the field claims worldwide, but that only
 * affects products imported after the fix. The catalogue already holds thousands
 * written the old way, and each one is a shopper being told a locked card redeems
 * anywhere.
 *
 * A sync alone will not correct them. `unified_key` contains the region, so a
 * re-import with a corrected region computes a *different* key and creates a second
 * product row rather than fixing the first. The key has to move with the region,
 * which is why this is a command and not a re-sync.
 */
class CorrectProductRegionsCommand extends Command
{
    protected $signature = 'catalog:correct-regions {--dry-run : Report what would change without writing}';

    protected $description = 'Correct products marked worldwide whose title names one country';

    public function handle(): int
    {
        $dryRun    = (bool) $this->option('dry-run');
        $corrected = 0;
        $collided  = 0;
        $examples  = [];

        $candidates = Product::query()
            ->where(fn ($q) => $q->whereNull('region_code')->orWhereIn('region_code', ['GLOBAL', 'WORLDWIDE', 'WW', 'ROW']))
            ->where('is_edited', false);

        $this->info($candidates->clone()->count().' products claim worldwide. Checking their titles.');

        $bar = $this->output->createProgressBar($candidates->clone()->count());

        $candidates->chunkById(500, function ($products) use (&$corrected, &$collided, &$examples, $dryRun, $bar) {
            foreach ($products as $product) {
                $bar->advance();

                $region = Regions::fromLabel($product->name);

                if ($region === null || Regions::isWorldwide($region)) {
                    continue;
                }

                $key = Product::keyFor(
                    $product->brand_slug ?: $product->brand_name ?: $product->name,
                    $region,
                    $product->platform,
                    $product->face_value_amount,
                    $product->face_value_currency
                );

                /*
                 * Another product already occupies the corrected identity. Merging the
                 * two is a decision about offers and order history, not a rename, so
                 * it is counted and left rather than done quietly here.
                 */
                if ($key !== $product->unified_key
                    && Product::where('unified_key', $key)->where('id', '!=', $product->id)->exists()) {
                    $collided++;

                    continue;
                }

                if (count($examples) < 5) {
                    $examples[] = sprintf('%s  ->  %s', substr($product->name, 0, 58), Regions::restrictionLabel($region));
                }

                if (! $dryRun) {
                    $product->timestamps = false;
                    $product->forceFill(['region_code' => $region, 'unified_key' => $key])->save();
                }

                $corrected++;
            }
        });

        $bar->finish();
        $this->newLine(2);

        foreach ($examples as $example) {
            $this->line('  '.$example);
        }

        $this->newLine();
        $this->info(($dryRun ? 'Would correct ' : 'Corrected ').$corrected.' product(s).');

        if ($collided > 0) {
            $this->warn($collided.' left alone: the corrected region collides with a product that already exists.');
        }

        if (! $dryRun && $corrected > 0) {
            $this->newLine();
            $this->comment('Run catalog:classify next. Storefront visibility follows the region.');
        }

        return self::SUCCESS;
    }
}
