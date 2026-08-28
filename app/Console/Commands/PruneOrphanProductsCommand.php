<?php

namespace App\Console\Commands;

use App\Models\Product;
use Illuminate\Console\Command;

/**
 * Remove catalogue rows that no supplier stands behind.
 *
 * A product with no offer cannot be priced, cannot be bought and cannot be listed.
 * Most of these are left over from an identity change: when a game stopped being
 * identified by its publisher and started being identified by its title, the offers
 * moved to correctly-titled rows and the old collapsed row was left holding nothing.
 *
 * Anything a person has edited is kept regardless. A curated description is work
 * somebody did, and a supplier dropping stock for a week is not a reason to bin it.
 */
class PruneOrphanProductsCommand extends Command
{
    protected $signature = 'catalog:prune-orphans
        {--stale : Also remove rows whose every offer is out of stock}
        {--dry-run : Report what would go, and delete nothing}';

    protected $description = 'Delete catalogue rows that have no supplier offer behind them';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        /*
         * Two kinds of dead row.
         *
         * A row with no offer at all can never be sold. A row whose every offer is
         * out of stock is the same in practice, and after an identity change it is
         * usually the old row a product has moved off: BitDefender ended up with
         * three rows apiece, one live and two left behind by earlier passes.
         *
         * The second kind is opt-in because retired offers are deliberately kept for
         * order history, and deleting the product takes its offers with it. Only run
         * it where that history does not exist or does not matter.
         */
        $orphans = Product::query()
            ->where('is_edited', false)
            ->when(
                $this->option('stale'),
                fn ($q) => $q->whereDoesntHave('supplierOffers', fn ($o) => $o->where('stock_available', true)),
                fn ($q) => $q->whereDoesntHave('supplierOffers'),
            );

        $total = $orphans->clone()->count();

        if ($total === 0) {
            $this->info('Nothing to prune. Every product has a supplier behind it.');

            return self::SUCCESS;
        }

        $this->line($total.' product(s) have '.($this->option('stale') ? 'no sellable offer' : 'no supplier offer').'.');
        $this->newLine();

        foreach ($orphans->clone()->limit(5)->get() as $product) {
            $this->line('  '.substr($product->name, 0, 60).'   ['.substr((string) $product->unified_key, 0, 40).']');
        }

        $kept = Product::whereDoesntHave('supplierOffers')->where('is_edited', true)->count();

        if ($kept > 0) {
            $this->newLine();
            $this->comment($kept.' more have no offer but were edited by hand, so they stay.');
        }

        if ($dryRun) {
            $this->newLine();
            $this->info('Dry run. Nothing deleted.');

            return self::SUCCESS;
        }

        $this->newLine();

        // Chunked by id rather than one delete: the table is large and a single
        // statement holding every matching row is how a sync times out behind it.
        $deleted = 0;

        $orphans->clone()->select('id')->chunkById(500, function ($rows) use (&$deleted) {
            $deleted += Product::whereIn('id', $rows->pluck('id'))->delete();
        });

        $this->info('Deleted '.$deleted.' product(s) with nothing behind them.');

        return self::SUCCESS;
    }
}
