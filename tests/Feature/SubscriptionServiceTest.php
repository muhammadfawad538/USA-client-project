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
 * Vault subscriptions.
 *
 * No payment gateway exists yet, so subscribe()/cancel() only change state here —
 * these tests are about entitlement (perks, credit, priority support), not billing.
 */
class SubscriptionServiceTest extends TestCase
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

    // -------------------------------------------------------- subscribing

    public function test_subscribing_creates_an_active_subscription(): void
    {
        $customer     = $this->customer();
        $subscription = $this->service()->subscribe($customer, Subscription::TIER_GOLD);

        $this->assertTrue($subscription->isActive());
        $this->assertSame('gold', $subscription->tier);
        $this->assertSame('40.00', $subscription->price_amount);
        $this->assertTrue($this->service()->isActive($customer));
    }

    public function test_silvers_signup_credit_is_granted_once_on_subscribe(): void
    {
        $customer = $this->customer();
        $this->service()->subscribe($customer, Subscription::TIER_SILVER);

        $this->assertSame(1, StoreCredit::where('customer_id', $customer->id)->count());
        $this->assertSame('5.00', StoreCredit::where('customer_id', $customer->id)->first()->amount_remaining);
    }

    public function test_gold_has_no_signup_credit_only_a_monthly_one(): void
    {
        $customer = $this->customer();
        $this->service()->subscribe($customer, Subscription::TIER_GOLD);

        $this->assertSame(0, StoreCredit::where('customer_id', $customer->id)->count());
    }

    public function test_an_unknown_tier_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->service()->subscribe($this->customer(), 'platinum');
    }

    // ---------------------------------------------------------- cancelling

    public function test_cancelling_stops_perks_immediately(): void
    {
        $customer     = $this->customer();
        $subscription = $this->service()->subscribe($customer, Subscription::TIER_DIAMOND);

        $this->service()->cancel($subscription);

        $this->assertFalse($this->service()->isActive($customer));
        $this->assertSame(0, $this->service()->perksFor($customer)['discount_percent']);
    }

    public function test_cancelling_does_not_touch_credit_already_granted(): void
    {
        $customer     = $this->customer();
        $subscription = $this->service()->subscribe($customer, Subscription::TIER_SILVER);

        $this->service()->cancel($subscription);

        $this->assertSame(1, StoreCredit::where('customer_id', $customer->id)->count());
    }

    // -------------------------------------------------------------- perks

    public function test_perks_for_a_non_subscriber_are_all_zero(): void
    {
        $perks = $this->service()->perksFor($this->customer());

        $this->assertNull($perks['tier']);
        $this->assertSame(0, $perks['discount_percent']);
        $this->assertSame(1.0, $perks['points_multiplier']);
        $this->assertFalse($perks['priority_support']);
    }

    public function test_diamond_perks_match_the_brief(): void
    {
        $customer = $this->customer();
        $this->service()->subscribe($customer, Subscription::TIER_DIAMOND);

        $perks = $this->service()->perksFor($customer);

        $this->assertSame('diamond', $perks['tier']);
        $this->assertSame(10, $perks['discount_percent']);
        $this->assertSame(5, $perks['discount_max_items']);
        $this->assertSame(3.0, $perks['points_multiplier']);
        $this->assertTrue($perks['priority_support']);
    }

    public function test_silver_has_no_priority_support(): void
    {
        $customer = $this->customer();
        $this->service()->subscribe($customer, Subscription::TIER_SILVER);

        $this->assertFalse($this->service()->perksFor($customer)['priority_support']);
        $this->assertFalse($customer->hasPrioritySupport());
    }

    public function test_the_loyalty_multiplier_is_looked_up_for_the_active_tier(): void
    {
        $customer = $this->customer();
        $this->service()->subscribe($customer, Subscription::TIER_GOLD);

        $this->assertSame(2.0, $this->service()->pointsMultiplierFor($customer));
    }

    // --------------------------------------------------------- gift claim

    public function test_the_claimable_gift_card_can_only_be_claimed_once(): void
    {
        $customer     = $this->customer();
        $subscription = $this->service()->subscribe($customer, Subscription::TIER_GOLD);

        $first  = $this->service()->claimGiftCard($subscription);
        $second = $this->service()->claimGiftCard($subscription);

        $this->assertNotNull($first);
        $this->assertSame('5.00', $first['card']->initial_balance);
        $this->assertNull($second);
        $this->assertSame(1, SubscriptionPerkClaim::count());
    }

    public function test_silver_has_no_claimable_gift_card(): void
    {
        $customer     = $this->customer();
        $subscription = $this->service()->subscribe($customer, Subscription::TIER_SILVER);

        $this->assertNull($this->service()->claimGiftCard($subscription));
    }

    // ------------------------------------------------------- monthly credit

    public function test_monthly_credit_is_not_granted_twice_for_the_same_period(): void
    {
        $customer     = $this->customer();
        $subscription = $this->service()->subscribe($customer, Subscription::TIER_GOLD);

        $first  = $this->service()->issueMonthlyCredit($subscription);
        $second = $this->service()->issueMonthlyCredit($subscription);

        $this->assertNotNull($first);
        $this->assertNull($second);
        $this->assertSame(1, StoreCredit::where('subscription_id', $subscription->id)->count());
    }

    public function test_the_credit_command_rolls_the_period_and_grants_credit(): void
    {
        $customer     = $this->customer();
        $subscription = $this->service()->subscribe($customer, Subscription::TIER_DIAMOND);
        $subscription->update(['current_period_ends_at' => now()->subDay()]);

        $this->artisan('subscriptions:issue-credits')->assertExitCode(0);

        $this->assertTrue($subscription->fresh()->current_period_ends_at->isFuture());
        $this->assertSame(1, StoreCredit::where('subscription_id', $subscription->id)->count());
        $this->assertSame('20.00', StoreCredit::where('subscription_id', $subscription->id)->first()->amount_remaining);
    }
}
