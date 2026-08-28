<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Jobs\ProcessG2GStoreSync;

class G2GSyncStore extends Command
{
    protected $signature = 'g2g:sync-store';

    protected $description = 'Sync G2G Store profile details via Queue';

    public function handle()
    {
        $this->info('Dispatching G2G Store Sync job to the queue...');

        ProcessG2GStoreSync::dispatch();
        $this->info('Store sync job successfully pushed to queue!');
        return Command::SUCCESS;
    }
}