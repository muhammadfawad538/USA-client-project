<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\StoreCredit;
use App\Models\Subscription;
use App\Models\SubscriptionPerkClaim;
use App\Services\Storefront\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * subscriptions:expire-lapsed-cancellations.
 *
 * STATUS_EXPIRED existed on the Subscription model but was never set anywhere.
 * This command gives it a narrow, bookkeeping-only job: a cancelled subscription
 * whose paid-for period has actually run out becomes "expired" instead of sitting
 * as "cancelled" forever. It changes nothing about access or entitlement --
 * SubscriptionService::cancel() already stops every perk the moment it runs,
 * long before this command would ever see the row -- and it must never touch an
 * active subscription, since without a payment gateway there is no signal that
 * would ever say "don't renew this one" (that's IssueSubscriptionCredits' job,
 * left untouched).
 */
class ExpireLapsedCancellationsTest extends TestCase
{
    use RefreshDatabase;

    private function customer(string $email = 'sam@example.test'): Customer
    {
        return Customer::create(['name' => 'Sam', 'email' => $email, 'password' => 'a-long-enough-password']);
    }

    private function service(): SubscriptionService
    {
        return app(SubscriptionService::class);
    }

    /** A: cancelled, and the period it was paid for has already ended. */
    public function test_a_cancelled_subscription_past_its_period_is_marked_expired(): void
    {
        $subscription = $this->service()->subscribe($this->customer(), Subscription::TIER_GOLD);
        $this->service()->cancel($subscription);
        $subscription->update(['current_period_ends_at' => now()->subDay()]);

        $this->artisan('subscriptions:expire-lapsed-cancellations')->assertExitCode(0);

        $this->assertSame(Subscription::STATUS_EXPIRED, $subscription->fresh()->status);
    }

    /** B: cancelled, but the period paid for hasn't ended yet -- stays cancelled. */
    public function test_a_cancelled_subscription_still_within_its_period_stays_cancelled(): void
    {
        $subscription = $this->service()->subscribe($this->customer(), Subscription::TIER_GOLD);
        $this->service()->cancel($subscription);
        $subscription->update(['current_period_ends_at' => now()->addDays(10)]);

        $this->artisan('subscriptions:expire-lapsed-cancellations')->assertExitCode(0);

        $this->assertSame(Subscription::STATUS_CANCELLED, $subscription->fresh()->status);
    }

    /** C: an active subscription is never touched, however old its period end is. */
    public function test_an_active_subscription_is_never_touched(): void
    {
        $subscription = $this->service()->subscribe($this->customer(), Subscription::TIER_GOLD);
        $subscription->update(['current_period_ends_at' => now()->subYear()]);

        $this->artisan('subscriptions:expire-lapsed-cancellations')->assertExitCode(0);

        $this->assertSame(Subscription::STATUS_ACTIVE, $subscription->fresh()->status);
    }

    /** D: an already-expired subscription is left exactly as it is. */
    public function test_an_already_expired_subscription_is_untouched(): void
    {
        $subscription = $this->service()->subscribe($this->customer(), Subscription::TIER_GOLD);
        $subscription->update([
            'status'                 => Subscription::STATUS_EXPIRED,
            'current_period_ends_at' => now()->subDay(),
        ]);

        $this->artisan('subscriptions:expire-lapsed-cancellations')->assertExitCode(0);

        $this->assertSame(Subscription::STATUS_EXPIRED, $subscription->fresh()->status);
    }

    /** A cancelled subscription with no period end at all is never expired -- nothing says its "period" has passed. */
    public function test_a_cancelled_subscription_with_no_period_end_is_never_expired(): void
    {
        $subscription = $this->service()->subscribe($this->customer(), Subscription::TIER_GOLD);
        $this->service()->cancel($subscription);
        $subscription->update(['current_period_ends_at' => null]);

        $this->artisan('subscriptions:expire-lapsed-cancellations')->assertExitCode(0);

        $this->assertSame(Subscription::STATUS_CANCELLED, $subscription->fresh()->status);
    }

    /** E: expiring a lapsed cancellation touches nothing beyond the subscription row itself. */
    public function test_expiring_does_not_change_loyalty_store_credit_or_perk_records(): void
    {
        $customer     = $this->customer();
        $subscription = $this->service()->subscribe($customer, Subscription::TIER_GOLD); // signup/monthly credit path
        $this->service()->claimGiftCard($subscription);

        $creditCountBefore = StoreCredit::where('customer_id', $customer->id)->count();
        $perkCountBefore   = SubscriptionPerkClaim::where('subscription_id', $subscription->id)->count();

        $this->service()->cancel($subscription);
        $subscription->update(['current_period_ends_at' => now()->subDay()]);

        $this->artisan('subscriptions:expire-lapsed-cancellations')->assertExitCode(0);

        $this->assertSame($creditCountBefore, StoreCredit::where('customer_id', $customer->id)->count());
        $this->assertSame($perkCountBefore, SubscriptionPerkClaim::where('subscription_id', $subscription->id)->count());
        $this->assertSame(Subscription::STATUS_EXPIRED, $subscription->fresh()->status);
    }

    /** F: running it again is a no-op -- nothing to re-expire, nothing to undo. */
    public function test_the_command_is_idempotent(): void
    {
        $subscription = $this->service()->subscribe($this->customer(), Subscription::TIER_GOLD);
        $this->service()->cancel($subscription);
        $subscription->update(['current_period_ends_at' => now()->subDay()]);

        $this->artisan('subscriptions:expire-lapsed-cancellations')->assertExitCode(0);
        $this->assertSame(Subscription::STATUS_EXPIRED, $subscription->fresh()->status);

        $this->artisan('subscriptions:expire-lapsed-cancellations')->assertExitCode(0);
        $this->assertSame(Subscription::STATUS_EXPIRED, $subscription->fresh()->status);
    }

    /** A mix of rows in one run, so the command's WHERE is proven selective, not just "works in isolation". */
    public function test_only_lapsed_cancellations_are_affected_among_a_mixed_batch(): void
    {
        $active   = $this->service()->subscribe($this->customer('active@example.test'), Subscription::TIER_SILVER);
        $lapsed   = $this->service()->subscribe($this->customer('lapsed@example.test'), Subscription::TIER_GOLD);
        $fresh    = $this->service()->subscribe($this->customer('fresh@example.test'), Subscription::TIER_DIAMOND);

        $this->service()->cancel($lapsed);
        $lapsed->update(['current_period_ends_at' => now()->subDay()]);

        $this->service()->cancel($fresh);
        $fresh->update(['current_period_ends_at' => now()->addDays(5)]);

        $this->artisan('subscriptions:expire-lapsed-cancellations')->assertExitCode(0);

        $this->assertSame(Subscription::STATUS_ACTIVE, $active->fresh()->status);
        $this->assertSame(Subscription::STATUS_EXPIRED, $lapsed->fresh()->status);
        $this->assertSame(Subscription::STATUS_CANCELLED, $fresh->fresh()->status);
    }
}
