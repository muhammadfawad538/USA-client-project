<?php

namespace App\Console\Commands;

use App\Services\ReviewMode;
use Illuminate\Console\Command;

/**
 * Flips the review environment between look-only and full access.
 *
 * One switch, no deployment. The environment is handed over read-only so the
 * client can look around without any risk of changing data, then opened up once
 * the build is signed off so the same account can exercise the whole platform.
 */
class SetReviewMode extends Command
{
    protected $signature = 'admin:review-mode {mode? : readonly or full}';

    protected $description = 'Show or set whether review accounts may change data';

    public function handle(): int
    {
        $mode = $this->argument('mode');

        if ($mode === null) {
            $this->info('Review mode is currently: '.ReviewMode::current().' ('.ReviewMode::label().')');
            $this->line('Change it with: php artisan admin:review-mode readonly|full');

            return self::SUCCESS;
        }

        if (! in_array($mode, [ReviewMode::READ_ONLY, ReviewMode::FULL], true)) {
            $this->error('Mode must be "readonly" or "full".');

            return self::FAILURE;
        }

        ReviewMode::set($mode);

        $this->newLine();

        if ($mode === ReviewMode::FULL) {
            $this->warn('Review accounts can now change data.');
            $this->line('The money guards are separate and still apply: no supplier order or');
            $this->line('marketplace listing can be made unless those switches are opened too.');
        } else {
            $this->info('Review accounts are now view only. They can open every screen and change nothing.');
        }

        return self::SUCCESS;
    }
}
