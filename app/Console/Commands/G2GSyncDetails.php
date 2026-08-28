<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Jobs\ProcessG2GDetailsSync;

class G2GSyncDetails extends Command
{
    /**
     * ટર્મિનલ કમાન્ડનું નામ
     */
    protected $signature = 'g2g:sync-details';

    /**
     * કમાન્ડનું ડિસ્ક્રિપ્શન
     */
    protected $description = 'Sync names for all official services, brands, and products from G2G';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $this->info('🚀 Executing G2G Details Sync Synchronously (Live Test)...');

        // ટર્મિનલ સ્ક્રીન પર લાઈવ રિપોર્ટ જોવા માટે dispatchSync નો ઉપયોગ કર્યો છે
        ProcessG2GDetailsSync::dispatchSync();

        $this->info('✅ Execution Finished Successfully!');
        return Command::SUCCESS;
    }
}