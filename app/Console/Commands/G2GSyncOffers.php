<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Jobs\ProcessG2GOffersSync;

class G2GSyncOffers extends Command
{
    protected $signature = 'g2g:sync-offers';
    protected $description = 'Sync G2G Live Offers, Prices, and stock via Queue';

    public function handle()
    {
        $this->info('Testing G2G Live Offers Sync Synchronously (Without Queue)...');

        ProcessG2GOffersSync::dispatchSync();

        $this->info('Offers sync execution completed!');
        return Command::SUCCESS;
    }
}