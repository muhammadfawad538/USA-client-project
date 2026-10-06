<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\LoyaltyEntry;
use App\Models\StoreCredit;
use App\Models\Subscription;
use App\Services\Storefront\LoyaltyLedger;
use App\Services\Storefront\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * DV Gold.
 *
 * The rules are the client's, from the brand portfolio: five points per unit spent,
 * a hundred points worth one unit back, and points expire six months after they were
 * earned.
 *
 * The expiry rule is what forces a ledger rather than a balance column. Points expire
 * from when they were *earned*, so the system has to know when each one arrived — a
 * single total cannot answer that, and cannot answer "where did my points go" either,
 * which is the first thing support will be asked.
 */
class LoyaltyLedgerTest extends TestCase
{
    use RefreshDatabase;

    private function customer(string $email = 'sam@example.test'): Customer
    {
        return Customer::create(['name' => 'Sam', 'email' => $email, 'password' => 'a-long-enough-password']);
    }

    private function ledger(): LoyaltyLedger
    {
        return app(LoyaltyLedger::class);
    }

    // ------------------------------------------------------------- earning

    public function test_points_are_earned_at_the_published_rate(): void
    {
        config(['loyalty.points_per_unit_spent' => 5]);

        $customer = $this->customer();
        $this->ledger()->award($customer, 20.00);

        $this->assertSame(100, $this->ledger()->balance($customer));
    }

    /** A hundred points is worth one unit back, so a hundred is one. */
    public function test_a_balance_has_a_cash_value(): void
    {
        config(['loyalty.points_per_unit_spent' => 5, 'loyalty.points_per_unit_value' => 100]);

        $customer = $this->customer();
        $this->ledger()->award($customer, 100.00);   // 500 points

        $this->assertSame(500, $this->ledger()->balance($customer));
        $this->assertSame(5.0, $this->ledger()->value($customer));
    }

    /**
     * A spend too small to earn a whole point earns nothing.
     *
     * Rounding up would let repeated tiny orders mint points out of nothing.
     */
    public function test_a_spend_below_one_point_earns_nothing(): void
    {
        config(['loyalty.points_per_unit_spent' => 5]);

        $customer = $this->customer();

        $this->assertNull($this->ledger()->award($customer, 0.10));
        $this->assertSame(0, $this->ledger()->balance($customer));
    }

    /** The subscriber multiplier applies on top of the standard rate, not in place of it. */
    public function test_a_multiplier_is_applied_on_top_of_the_standard_rate(): void
    {
        config(['loyalty.points_per_unit_spent' => 5]);

        $customer = $this->customer();
        $this->ledger()->award($customer, 20.00, null, 2.0);   // 20 * 5 * 2

        $this->assertSame(200, $this->ledger()->balance($customer));
    }

    public function test_an_earning_carries_its_own_expiry(): void
    {
        config(['loyalty.expires_after_months' => 6]);

        $entry = $this->ledger()->award($this->customer(), 10.00);

        $this->assertNotNull($entry->expires_at);
        $this->assertTrue($entry->expires_at->isAfter(now()->addMonths(5)));
    }

    // ------------------------------------------------------------ spending

    public function test_points_can_be_redeemed(): void
    {
        config(['loyalty.points_per_unit_spent' => 5]);

        $customer = $this->customer();
        $this->ledger()->award($customer, 100.00);   // 500

        $this->assertTrue($this->ledger()->redeem($customer, 200));
        $this->assertSame(300, $this->ledger()->balance($customer));
    }

    /**
     * All or nothing.
     *
     * A partial redemption would take a customer's points and give back less discount
     * than they paid for.
     */
    public function test_redeeming_more_than_the_balance_changes_nothing(): void
    {
        config(['loyalty.points_per_unit_spent' => 5]);

        $customer = $this->customer();
        $this->ledger()->award($customer, 20.00);   // 100

        $this->assertFalse($this->ledger()->redeem($customer, 500));
        $this->assertSame(100, $this->ledger()->balance($customer));
        $this->assertSame(0, LoyaltyEntry::where('type', LoyaltyEntry::TYPE_REDEEM)->count());
    }

    /**
     * Oldest first, and it matters.
     *
     * Spending the newest points would burn ones with months left while ones about to
     * expire sat untouched, and the customer would simply lose them.
     */
    public function test_the_points_closest_to_expiry_are_spent_first(): void
    {
        config(['loyalty.points_per_unit_spent' => 5]);

        $customer = $this->customer();

        $old = $this->ledger()->award($customer, 20.00);   // 100 points
        $old->update(['expires_at' => now()->addDays(3)]);

        $new = $this->ledger()->award($customer, 20.00);   // 100 points
        $new->update(['expires_at' => now()->addMonths(6)]);

        $this->ledger()->redeem($customer, 100);

        $this->assertSame(0, $old->fresh()->points_remaining, 'The points about to expire go first');
        $this->assertSame(100, $new->fresh()->points_remaining);
    }

    public function test_a_redemption_spans_more_than_one_earning(): void
    {
        config(['loyalty.points_per_unit_spent' => 5]);

        $customer = $this->customer();
        $this->ledger()->award($customer, 20.00);   // 100
        $this->ledger()->award($customer, 20.00);   // 100

        $this->assertTrue($this->ledger()->redeem($customer, 150));
        $this->assertSame(50, $this->ledger()->balance($customer));
    }

    // ------------------------------------------------------------- expiry

    public function test_points_expire_and_leave_a_record(): void
    {
        config(['loyalty.points_per_unit_spent' => 5]);

        $customer = $this->customer();
        $entry    = $this->ledger()->award($customer, 20.00);

        $entry->update(['expires_at' => now()->subDay()]);

        $this->assertSame(100, $this->ledger()->expire());
        $this->assertSame(0, $this->ledger()->balance($customer));

        // Written down rather than quietly zeroed, so "where did my points go" has an
        // answer.
        $this->assertSame(1, LoyaltyEntry::where('type', LoyaltyEntry::TYPE_EXPIRE)->count());
        $this->assertSame(-100, LoyaltyEntry::where('type', LoyaltyEntry::TYPE_EXPIRE)->first()->points);

        // The record must not hardcode a duration that can drift from the
        // configured expiry period.
        $this->assertStringNotContainsString(
            'six months',
            LoyaltyEntry::where('type', LoyaltyEntry::TYPE_EXPIRE)->first()->description
        );
    }

    /** Expired points are not spendable even before the job has run. */
    public function test_an_expired_earning_is_not_counted_in_the_balance(): void
    {
        $customer = $this->customer();
        $this->ledger()->award($customer, 20.00)->update(['expires_at' => now()->subDay()]);

        $this->assertSame(0, $this->ledger()->balance($customer));
        $this->assertFalse($this->ledger()->redeem($customer, 50));
    }

    /**
     * Expiry is per earning, not per account.
     *
     * A new purchase must not extend the life of points earned months earlier.
     */
    public function test_a_new_purchase_does_not_extend_older_points(): void
    {
        config(['loyalty.points_per_unit_spent' => 5]);

        $customer = $this->customer();

        $old = $this->ledger()->award($customer, 20.00);
        $old->update(['expires_at' => now()->subDay()]);

        $this->ledger()->award($customer, 20.00);

        $this->ledger()->expire();

        $this->assertSame(100, $this->ledger()->balance($customer), 'Only the new points survive');
    }

    public function test_points_expiring_soon_are_reported(): void
    {
        config(['loyalty.points_per_unit_spent' => 5]);

        $customer = $this->customer();
        $this->ledger()->award($customer, 20.00)->update(['expires_at' => now()->addDays(10)]);
        $this->ledger()->award($customer, 20.00)->update(['expires_at' => now()->addMonths(5)]);

        $this->assertSame(100, $this->ledger()->expiringSoon($customer));
    }

    // -------------------------------------------------------------- tiers

    /** A tier reflects custom, so spending points must not demote anyone. */
    public function test_a_tier_is_based_on_points_earned_not_the_balance(): void
    {
        config(['loyalty.points_per_unit_spent' => 5, 'loyalty.tiers' => [
            ['name' => 'Bronze', 'points' => 0],
            ['name' => 'Silver', 'points' => 2500],
        ]]);

        $customer = $this->customer();
        $this->ledger()->award($customer, 600.00);   // 3,000 points

        $this->ledger()->redeem($customer, 3000);

        $standing = $this->ledger()->standing($customer);

        $this->assertSame('Silver', $standing['tier']);
        $this->assertSame(0, $this->ledger()->balance($customer));
    }

    public function test_the_next_tier_and_the_gap_are_reported(): void
    {
        config(['loyalty.points_per_unit_spent' => 5, 'loyalty.tiers' => [
            ['name' => 'Bronze', 'points' => 0],
            ['name' => 'Silver', 'points' => 2500],
        ]]);

        $customer = $this->customer();
        $this->ledger()->award($customer, 100.00);   // 500 points

        $standing = $this->ledger()->standing($customer);

        $this->assertSame('Bronze', $standing['tier']);
        $this->assertSame('Silver', $standing['next']);
        $this->assertSame(2000, $standing['needed']);
    }

    // -------------------------------------------------------------- screen

    public function test_a_customer_sees_their_own_balance(): void
    {
        config(['loyalty.points_per_unit_spent' => 5]);

        $customer = $this->customer();
        $this->ledger()->award($customer, 100.00);

        $this->actingAs($customer, 'customer')
            ->get(route('shop.loyalty'))
            ->assertOk()
            ->assertSee('500')
            ->assertSee('DV Gold');
    }

    public function test_the_loyalty_page_needs_a_signed_in_customer(): void
    {
        $this->get(route('shop.loyalty'))->assertRedirect();
    }

    /** The balances are per customer, which is worth pinning before money is involved. */
    public function test_one_customers_points_are_not_anothers(): void
    {
        $sam   = $this->customer();
        $other = $this->customer('other@example.test');

        $this->ledger()->award($sam, 100.00);

        $this->assertSame(0, $this->ledger()->balance($other));
    }

    public function test_the_expiry_command_runs(): void
    {
        $customer = $this->customer();
        $this->ledger()->award($customer, 20.00)->update(['expires_at' => now()->subDay()]);

        $this->artisan('loyalty:expire')->assertExitCode(0);

        $this->assertSame(0, $this->ledger()->balance($customer));
    }

    // ------------------------------------------------- milestone redemption

    /** A: exactly $5 for 500 points, not a penny more or less. */
    public function test_500_points_redeems_for_exactly_5_store_credit(): void
    {
        $customer = $this->customer();
        $this->ledger()->award($customer, 1000.00); // 2500 pts at the default 2.5/unit rate

        $credit = $this->ledger()->redeemMilestone($customer, 500);

        $this->assertSame(5.0, (float) $credit->amount);
    }

    /** B */
    public function test_1000_points_redeems_for_exactly_10_store_credit(): void
    {
        $customer = $this->customer();
        $this->ledger()->award($customer, 1000.00);

        $credit = $this->ledger()->redeemMilestone($customer, 1000);

        $this->assertSame(10.0, (float) $credit->amount);
    }

    /** C */
    public function test_2000_points_redeems_for_exactly_20_store_credit(): void
    {
        $customer = $this->customer();
        $this->ledger()->award($customer, 1000.00);

        $credit = $this->ledger()->redeemMilestone($customer, 2000);

        $this->assertSame(20.0, (float) $credit->amount);
    }

    /** D: not enough points returns null and changes nothing. */
    public function test_insufficient_points_are_rejected(): void
    {
        $customer = $this->customer();
        $this->ledger()->award($customer, 10.00); // 25 points, nowhere near 500

        $this->assertNull($this->ledger()->redeemMilestone($customer, 500));
        $this->assertSame(0, StoreCredit::count());
    }

    /** E: only the three published milestones exist -- nothing else is even attempted. */
    public function test_arbitrary_milestone_values_are_rejected(): void
    {
        $customer = $this->customer();
        $this->ledger()->award($customer, 10000.00); // plenty of points either way

        foreach ([501, 750, 1500, -500, 0, 1] as $bogus) {
            try {
                $this->ledger()->redeemMilestone($customer, $bogus);
                $this->fail("Expected \"{$bogus}\" to be rejected as an invalid milestone.");
            } catch (InvalidArgumentException $e) {
                // expected
            }
        }

        $this->assertSame(0, StoreCredit::count());
    }

    /** F: the credit amount is always the server's own fixed mapping, never whatever the request also sent. */
    public function test_the_http_endpoint_ignores_a_manipulated_credit_amount(): void
    {
        $customer = $this->customer();
        $this->ledger()->award($customer, 1000.00);

        $this->actingAs($customer, 'customer')
            ->post(route('shop.loyalty.redeem'), ['points' => 500, 'amount' => 999, 'credit' => 999])
            ->assertRedirect();

        $this->assertSame(5.0, (float) StoreCredit::sole()->amount, 'The extra request fields must have no effect');
    }

    /** E (HTTP layer): the route itself must refuse anything outside the three milestones with a 422, not just the service. */
    public function test_the_http_endpoint_rejects_non_milestone_point_values(): void
    {
        $customer = $this->customer();
        $this->ledger()->award($customer, 10000.00);

        foreach ([501, 750, 1500, -500, 0] as $bogus) {
            $this->actingAs($customer, 'customer')
                ->post(route('shop.loyalty.redeem'), ['points' => $bogus])
                ->assertSessionHasErrors('points');
        }

        $this->assertSame(0, StoreCredit::count());
    }

    /** G: points are actually deducted through the real ledger, oldest-first, same as any other redemption. */
    public function test_redeeming_a_milestone_deducts_points_through_the_existing_ledger(): void
    {
        $customer = $this->customer();
        $this->ledger()->award($customer, 1000.00); // 2500 points

        $this->ledger()->redeemMilestone($customer, 500);

        $this->assertSame(2000, $this->ledger()->balance($customer));
        $this->assertSame(1, LoyaltyEntry::where('type', LoyaltyEntry::TYPE_REDEEM)->where('points', -500)->count());
    }

    /** H: the store credit row itself is real, with the right currency and source. */
    public function test_redeeming_a_milestone_creates_a_real_store_credit_grant(): void
    {
        $customer = $this->customer(); // currency not set -> USD fallback

        $this->ledger()->award($customer, 1000.00);

        $credit = $this->ledger()->redeemMilestone($customer, 1000);

        $this->assertDatabaseHas('store_credits', [
            'id'               => $credit->id,
            'customer_id'      => $customer->id,
            'amount'           => '10.00',
            'amount_remaining' => '10.00',
            'currency'         => 'USD',
            'source'           => StoreCredit::SOURCE_LOYALTY_REDEMPTION,
        ]);
    }

    /** I: a rejected redemption (insufficient points) must never leave a store credit behind. */
    public function test_a_failed_redemption_creates_no_store_credit(): void
    {
        $customer = $this->customer();
        $this->ledger()->award($customer, 1.00); // 2 points

        $this->ledger()->redeemMilestone($customer, 500);

        $this->assertSame(0, StoreCredit::count());
    }

    /** J: this is loyalty, not a subscriber perk -- a customer with no subscription at all must be able to redeem. */
    public function test_a_standard_non_subscriber_customer_can_redeem(): void
    {
        $customer = $this->customer();
        $this->ledger()->award($customer, 1000.00);

        $this->assertNull(app(SubscriptionService::class)->activeSubscription($customer));

        $credit = $this->ledger()->redeemMilestone($customer, 500);

        $this->assertNotNull($credit);
    }

    /** K: cancelling a subscription must not touch points already earned, or the ability to redeem them. */
    public function test_a_customer_with_a_cancelled_subscription_can_still_redeem_already_earned_points(): void
    {
        $customer     = $this->customer();
        $subscription = app(SubscriptionService::class)->subscribe($customer, Subscription::TIER_GOLD);

        $this->ledger()->award($customer, 1000.00);

        app(SubscriptionService::class)->cancel($subscription);

        $credit = $this->ledger()->redeemMilestone($customer, 500);

        $this->assertNotNull($credit);
        $this->assertSame(2000, $this->ledger()->balance($customer));
    }

    /** L: once 500 points are spent, a second redemption attempt for the same points must fail, not double-spend. */
    public function test_the_same_points_cannot_be_redeemed_twice(): void
    {
        $customer = $this->customer();
        $this->ledger()->award($customer, 200.00); // exactly 500 points, nothing left over

        $first  = $this->ledger()->redeemMilestone($customer, 500);
        $second = $this->ledger()->redeemMilestone($customer, 500);

        $this->assertNotNull($first);
        $this->assertNull($second, 'The points were already spent by the first redemption');
        $this->assertSame(1, StoreCredit::count());
    }
}
