<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Jobs\ProcessG2GServicesSync;

class G2GSyncServices extends Command
{
    protected $signature = 'g2g:sync-services';
    protected $description = 'Sync G2G Services and clean obsolete data via Queue';

    public function handle()
    {
        $this->info('Dispatching G2G Services Sync process to the queue...');

        ProcessG2GServicesSync::dispatch();

        $this->info('Services sync job successfully pushed to queue!');
        return Command::SUCCESS;
    }
}