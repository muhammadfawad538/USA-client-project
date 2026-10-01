<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\LoyaltyEntry;
use App\Models\StoreCredit;
use App\Models\Subscription;
use App\Models\SubscriptionPerkClaim;
use App\Models\User;
use App\Services\Storefront\LoyaltyLedger;
use App\Services\Storefront\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Admin visibility and manual correction for subscriptions, store credit and DV
 * Gold -- no payment, no activation, nothing that bypasses the existing ledgers.
 */
class AdminSubscriptionManagementTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function customer(string $email = 'sam@example.test'): Customer
    {
        return Customer::create(['name' => 'Sam', 'email' => $email, 'password' => 'a-long-enough-password', 'currency' => 'USD']);
    }

    // --------------------------------------------------------- subscriptions

    public function test_an_admin_can_list_subscriptions(): void
    {
        $subscription = app(SubscriptionService::class)->subscribe($this->customer(), Subscription::TIER_GOLD);

        $this->actingAs($this->admin())
            ->get(route('admin.subscriptions.index'))
            ->assertOk()
            ->assertSee('Sam')
            ->assertSee('Gold Vault');
    }

    public function test_an_admin_can_view_a_subscription_with_its_perk_claims(): void
    {
        $customer     = $this->customer();
        $subscription = app(SubscriptionService::class)->subscribe($customer, Subscription::TIER_GOLD);
        app(SubscriptionService::class)->claimGiftCard($subscription);

        $this->actingAs($this->admin())
            ->get(route('admin.subscriptions.show', $subscription))
            ->assertOk()
            ->assertSee('gift_card')
            ->assertSee(SubscriptionPerkClaim::sole()->giftCard->maskedCode());
    }

    public function test_support_cannot_reach_subscriptions(): void
    {
        $subscription = app(SubscriptionService::class)->subscribe($this->customer(), Subscription::TIER_GOLD);

        $this->actingAs(User::factory()->create(['role' => User::ROLE_SUPPORT]))
            ->get(route('admin.subscriptions.show', $subscription))
            ->assertRedirect(route('admin.support.index'));
    }

    public function test_the_screen_needs_a_login(): void
    {
        $this->get(route('admin.subscriptions.index'))->assertRedirect();
    }

    // --------------------------------------------------------- store credit

    public function test_an_admin_can_view_a_customers_credit_ledger(): void
    {
        $customer = $this->customer();
        app(\App\Services\Storefront\StoreCreditLedger::class)->grant($customer, 15.00, 'USD', StoreCredit::SOURCE_ADMIN_GRANT);

        $this->actingAs($this->admin())
            ->get(route('admin.customers.credits', $customer))
            ->assertOk()
            ->assertSee('15.00');
    }

    public function test_an_admin_can_grant_store_credit(): void
    {
        $customer = $this->customer();

        $this->actingAs($this->admin())
            ->post(route('admin.customers.credits.grant', $customer), [
                'amount'   => 25.00,
                'currency' => 'USD',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('store_credits', [
            'customer_id' => $customer->id,
            'amount'      => '25.00',
            'source'      => StoreCredit::SOURCE_ADMIN_GRANT,
        ]);
    }

    public function test_granting_requires_a_positive_amount(): void
    {
        $customer = $this->customer();

        $this->actingAs($this->admin())
            ->post(route('admin.customers.credits.grant', $customer), ['amount' => -5, 'currency' => 'USD'])
            ->assertSessionHasErrors('amount');

        $this->assertSame(0, StoreCredit::count());
    }

    public function test_a_viewer_in_read_only_mode_cannot_grant_credit(): void
    {
        $customer = $this->customer();

        $this->actingAs(User::factory()->create(['role' => User::ROLE_VIEWER]))
            ->post(route('admin.customers.credits.grant', $customer), ['amount' => 25, 'currency' => 'USD']);

        $this->assertSame(0, StoreCredit::count());
    }

    // --------------------------------------------------------------- loyalty

    public function test_an_admin_can_view_a_customers_loyalty_ledger(): void
    {
        $customer = $this->customer();
        app(LoyaltyLedger::class)->award($customer, 10.00);

        $this->actingAs($this->admin())
            ->get(route('admin.customers.loyalty', $customer))
            ->assertOk()
            ->assertSee('Earn');
    }

    public function test_an_admin_can_credit_loyalty_points(): void
    {
        $customer = $this->customer();

        $this->actingAs($this->admin())
            ->post(route('admin.customers.loyalty.adjust', $customer), [
                'points'      => 300,
                'description' => 'Goodwill credit',
            ])
            ->assertRedirect();

        $this->assertSame(300, app(LoyaltyLedger::class)->balance($customer));
        $this->assertDatabaseHas('loyalty_entries', [
            'customer_id' => $customer->id,
            'type'        => LoyaltyEntry::TYPE_ADJUST,
            'points'      => 300,
        ]);
    }

    public function test_an_admin_can_debit_loyalty_points(): void
    {
        $customer = $this->customer();
        app(LoyaltyLedger::class)->award($customer, 10.00); // 25 points at the default rate

        $this->actingAs($this->admin())
            ->post(route('admin.customers.loyalty.adjust', $customer), [
                'points'      => -10,
                'description' => 'Support correction',
            ])
            ->assertRedirect();

        $this->assertSame(15, app(LoyaltyLedger::class)->balance($customer));
    }

    public function test_debiting_more_than_the_balance_is_rejected(): void
    {
        $customer = $this->customer();

        $this->actingAs($this->admin())
            ->post(route('admin.customers.loyalty.adjust', $customer), [
                'points'      => -500,
                'description' => 'Too much',
            ])
            ->assertSessionHasErrors('points');

        $this->assertSame(0, LoyaltyEntry::count());
    }

    public function test_an_adjustment_of_zero_is_rejected(): void
    {
        $customer = $this->customer();

        $this->actingAs($this->admin())
            ->post(route('admin.customers.loyalty.adjust', $customer), [
                'points'      => 0,
                'description' => 'Nothing',
            ])
            ->assertSessionHasErrors('points');
    }
}
