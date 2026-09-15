<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\LoyaltyEntry;
use App\Services\Storefront\LoyaltyLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
}
