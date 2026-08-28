<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\G2GProductAttributeRelation;
use App\Jobs\ProcessG2GProductPricingSync;

class G2GSyncPricing extends Command
{
    protected $signature = 'g2g:sync-pricing';
    protected $description = 'Dispatch pricing sync jobs to the queue for all product-attribute combinations';

    public function handle()
    {
        $this->info('Gathering product-attribute maps and pushing to queue...');

        $relations = G2GProductAttributeRelation::select('product_id', 'attribute_group_id', 'attribute_id')
            ->get()
            ->groupBy('product_id');

        if ($relations->isEmpty()) {
            $this->warn('No product attributes found in relation table. Run [g2g:sync-attributes] first.');
            return Command::FAILURE;
        }

        $count = 0;
        foreach ($relations as $productId => $items) {
            
            $attributesPayload = [];
            foreach ($items as $item) {
                $attributesPayload[] = [
                    'attribute_group_id' => $item->attribute_group_id,
                    'attribute_id'       => $item->attribute_id
                ];
            }

            $this->info("Dispatching background pricing job for Product ID: {$productId}");

            ProcessG2GProductPricingSync::dispatch($productId, $attributesPayload);
            $count++;
        }

        $this->info("Successfully pushed {$count} product pricing jobs into the queue!");
        return Command::SUCCESS;
    }
}