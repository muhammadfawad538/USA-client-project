<?php

namespace App\Console\Commands;

use App\Services\Storefront\PreorderService;
use Illuminate\Console\Command;

/**
 * Put pre-ordered titles on general sale the day they launch.
 *
 * The client asked for releases to "automatically push to the storefront when
 * released". Without this a launched title would sit in the pre-order section
 * indefinitely, still unbuyable, while customers who reserved it waited on nothing.
 */
class ReleasePreorders extends Command
{
    protected $signature = 'preorders:release';

    protected $description = 'Release pre-ordered titles whose date has arrived, and ready their reservations';

    public function handle(PreorderService $preorders): int
    {
        ['released' => $released, 'reservations' => $reservations] = $preorders->releaseDueTitles();

        $this->info($released === 0
            ? 'Nothing was due for release.'
            : sprintf('%d title(s) released, %d reservation(s) now ready to complete.', $released, $reservations));

        return self::SUCCESS;
    }
}
