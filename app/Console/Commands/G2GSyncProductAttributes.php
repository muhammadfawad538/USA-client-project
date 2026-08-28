<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\G2GProduct;
use App\Jobs\ProcessG2GProductAttributesSync;

class G2GSyncProductAttributes extends Command
{
    /**
     * The name and signature of the console command.
     *
                 */
    protected $signature = 'g2g:sync-attributes';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Fetch and sync nested relational attributes for exactly 200 products via database queue';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $this->info('Fetching up to 200 products from database to sync their attributes...');

        $products = G2GProduct::select('product_id', 'product_name')
            ->limit(200)
            ->get();

        if ($products->isEmpty()) {
            $this->warn('No products found in the database. Please run [g2g:sync-products] first.');
            return Command::FAILURE;
        }

        $count = 0;
        foreach ($products as $product) {
            $productId = trim($product->product_id);

            if (empty($productId)) {
                continue;
            }

            $this->info("Dispatching relational attribute sync job for: {$product->product_name} ({$productId})");
            
            ProcessG2GProductAttributesSync::dispatch($productId);
            $count++;
        }

        $this->info("Successfully pushed {$count} product attribute sync jobs into the queue!");
        return Command::SUCCESS;
    }
}