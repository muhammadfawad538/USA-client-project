<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\G2GService;
use App\Jobs\ProcessG2GBrandsSync;

class G2GSyncBrands extends Command
{
    protected $signature = 'g2g:sync-brands';
    
    protected $description = 'Loop through saved services and dispatch brand sync jobs to queue';

    public function handle()
    {
        $this->info('Fetching services from database...');

        G2GService::chunk(10, function ($services) {
            foreach ($services as $service) {
                
                $serviceId = trim($service->service_id ?? '');
                $serviceName = trim($service->service_name ?? '');

                if (empty($serviceId)) {
                    $this->warn("Skipping a service row: Service ID is missing.");
                    continue;
                }

                if (empty($serviceName)) {
                    $serviceName = "Service-" . $serviceId;
                }

                $this->info("Dispatching background brand sync job for service: {$serviceName}");

                ProcessG2GBrandsSync::dispatch($serviceId, $serviceName);
            }
        });

        $this->info('All brand sync jobs have been successfully pushed to the queue!');
        return Command::SUCCESS;
    }
}