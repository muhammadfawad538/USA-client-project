<?php

namespace App\Console\Commands;

use App\Models\Subscription;
use App\Services\Storefront\SubscriptionService;
use Illuminate\Console\Command;

/**
 * Roll subscription billing periods forward and grant each tier's monthly store
 * credit for the new period.
 *
 * The two happen together on purpose: a period has to roll forward before the
 * next credit is granted against it, otherwise the "already issued this period"
 * check in SubscriptionService::issueMonthlyCredit() would keep blocking it.
 */
class IssueSubscriptionCredits extends Command
{
    protected $signature = 'subscriptions:issue-credits';

    protected $description = "Roll over subscription billing periods and grant each tier's monthly store credit";

    public function handle(SubscriptionService $subscriptions): int
    {
        $issued = 0;

        Subscription::where('status', Subscription::STATUS_ACTIVE)
            ->where('current_period_ends_at', '<=', now())
            ->chunkById(200, function ($batch) use ($subscriptions, &$issued) {
                foreach ($batch as $subscription) {
                    $subscription->update([
                        'current_period_starts_at' => now(),
                        'current_period_ends_at'   => now()->addDays(30),
                    ]);

                    if ($subscriptions->issueMonthlyCredit($subscription)) {
                        $issued++;
                    }
                }
            });

        $this->info($issued === 0
            ? 'No monthly credits were due.'
            : $issued.' monthly credit(s) issued.');

        return self::SUCCESS;
    }
}
