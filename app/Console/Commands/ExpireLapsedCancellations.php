<?php

namespace App\Console\Commands;

use App\Models\Subscription;
use Illuminate\Console\Command;

/**
 * Give a lapsed cancellation its final state.
 *
 * SubscriptionService::cancel() already stops every perk immediately -- this
 * command changes nothing about access or entitlement. It only renames a
 * cancelled subscription to "expired" once its paid-for period has actually run
 * out, so STATUS_EXPIRED means something instead of sitting unused, and a
 * subscriptions list isn't full of "cancelled" rows that are really long over.
 *
 * Deliberately narrow: this is bookkeeping only, not a billing decision. An
 * ACTIVE subscription is never touched here -- without a payment gateway there
 * is no signal that would ever say "don't renew this one," so the unconditional
 * rollover in IssueSubscriptionCredits is untouched and stays exactly as it is
 * until Stripe exists. Store credit, loyalty points and perk claims are likewise
 * untouched: they already survive cancellation (see cancel()'s own docblock),
 * and this command never reads or writes any of those tables.
 */
class ExpireLapsedCancellations extends Command
{
    protected $signature = 'subscriptions:expire-lapsed-cancellations';

    protected $description = 'Mark cancelled subscriptions whose paid-for period has ended as expired';

    public function handle(): int
    {
        // A single bulk update rather than a per-row loop: there is nothing to
        // decide per subscription, and the where clause itself is what makes a
        // repeat run a no-op -- an already-expired row no longer matches
        // status=cancelled, so running this twice in a row touches nothing the
        // second time.
        $expired = Subscription::where('status', Subscription::STATUS_CANCELLED)
            ->whereNotNull('current_period_ends_at')
            ->where('current_period_ends_at', '<=', now())
            ->update(['status' => Subscription::STATUS_EXPIRED]);

        $this->info($expired === 0
            ? 'No lapsed cancellations to expire.'
            : $expired.' cancelled subscription(s) marked expired.');

        return self::SUCCESS;
    }
}
