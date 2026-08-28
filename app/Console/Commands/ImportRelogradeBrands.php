<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Jobs\ImportRelogradeBrandsJob;

class ImportRelogradeBrands extends Command
{
    protected $signature = 'relograde:brands';
    protected $description = 'Dispatch background job to import all Relograde brands';

    public function handle(): int
    {
        $this->info('Dispatching ImportRelogradeBrandsJob to the background queue...');
        
        ImportRelogradeBrandsJob::dispatch();

        $this->info('Job successfully dispatched!');
        return self::SUCCESS;
    }
}