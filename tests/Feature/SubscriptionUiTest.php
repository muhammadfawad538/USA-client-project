<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Subscription;
use App\Services\Storefront\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SubscriptionUiTest extends TestCase
{
    use RefreshDatabase;

    private function customer(string $email = 'sam@example.test'): Customer
    {
        return Customer::create(['name' => 'Sam', 'email' => $email, 'password' => 'a-long-enough-password']);
    }

    // -------------------------------------------------------------- pricing

    public function test_the_pricing_page_lists_all_three_tiers(): void
    {
        $this->get(route('shop.subscriptions'))
            ->assertOk()
            ->assertSee('Silver Vault')
            ->assertSee('Gold Vault')
            ->assertSee('Diamond Vault')
            ->assertSee('20.00')
            ->assertSee('40.00')
            ->assertSee('80.00');
    }

    public function test_the_pricing_page_is_open_to_guests(): void
    {
        $this->get(route('shop.subscriptions'))->assertOk();
    }

    // ------------------------------------------------------------ subscribe

    public function test_a_signed_in_customer_can_subscribe(): void
    {
        $customer = $this->customer();

        $this->actingAs($customer, 'customer')
            ->post(route('shop.subscriptions.subscribe', 'gold'))
            ->assertRedirect(route('shop.account.subscription'));

        $this->assertSame(1, Subscription::where('customer_id', $customer->id)->where('tier', 'gold')->count());
    }

    public function test_subscribing_needs_a_signed_in_customer(): void
    {
        $this->post(route('shop.subscriptions.subscribe', 'gold'))->assertRedirect();

        $this->assertSame(0, Subscription::count());
    }

    public function test_an_already_subscribed_customer_cannot_double_subscribe(): void
    {
        $customer = $this->customer();
        app(SubscriptionService::class)->subscribe($customer, Subscription::TIER_SILVER);

        $this->actingAs($customer, 'customer')
            ->post(route('shop.subscriptions.subscribe', 'gold'));

        $this->assertSame(1, Subscription::where('customer_id', $customer->id)->count());
    }

    // ------------------------------------------------------------ dashboard

    public function test_the_dashboard_needs_a_signed_in_customer(): void
    {
        $this->get(route('shop.account.subscription'))->assertRedirect();
    }

    public function test_the_dashboard_shows_the_active_tier_and_perks(): void
    {
        $customer = $this->customer();
        app(SubscriptionService::class)->subscribe($customer, Subscription::TIER_DIAMOND);

        $this->actingAs($customer, 'customer')
            ->get(route('shop.account.subscription'))
            ->assertOk()
            ->assertSee('Diamond Vault')
            ->assertSee('10% on up to 5 items');
    }

    public function test_the_dashboard_without_a_subscription_points_to_the_tiers(): void
    {
        $this->actingAs($this->customer(), 'customer')
            ->get(route('shop.account.subscription'))
            ->assertOk()
            ->assertSee('do not have an active subscription');
    }

    // --------------------------------------------------------------- claim

    public function test_claiming_the_gift_card_shows_the_code_once(): void
    {
        $customer     = $this->customer();
        $subscription = app(SubscriptionService::class)->subscribe($customer, Subscription::TIER_GOLD);

        $this->actingAs($customer, 'customer')
            ->post(route('shop.account.subscription.claim-gift-card', $subscription))
            ->assertRedirect(route('shop.account.subscription'));

        $this->actingAs($customer, 'customer')
            ->get(route('shop.account.subscription'))
            ->assertOk()
            ->assertSee('save this now');
    }

    public function test_claiming_can_be_sent_to_a_recipient_instead(): void
    {
        \Illuminate\Support\Facades\Mail::fake();

        $customer     = $this->customer();
        $subscription = app(SubscriptionService::class)->subscribe($customer, Subscription::TIER_GOLD);

        $this->actingAs($customer, 'customer')
            ->post(route('shop.account.subscription.claim-gift-card', $subscription), [
                'recipient_name'  => 'Alex Friend',
                'recipient_email' => 'alex@example.test',
            ])
            ->assertRedirect(route('shop.account.subscription'))
            ->assertSessionMissing('subscription_gift_card_claim');

        $this->assertSame('alex@example.test', \App\Models\GiftCard::sole()->recipient_email);
    }

    /** A recipient email with no name must be rejected rather than silently sent with a blank name. */
    public function test_a_recipient_email_requires_a_recipient_name(): void
    {
        $customer     = $this->customer();
        $subscription = app(SubscriptionService::class)->subscribe($customer, Subscription::TIER_GOLD);

        $this->actingAs($customer, 'customer')
            ->post(route('shop.account.subscription.claim-gift-card', $subscription), [
                'recipient_email' => 'alex@example.test',
            ])
            ->assertSessionHasErrors('recipient_name');

        $this->assertSame(0, \App\Models\GiftCard::count());
    }

    /** The request cannot control the amount, expiry, subscription or customer -- only recipient details are ever read. */
    public function test_the_request_cannot_override_amount_expiry_or_whose_subscription_it_is(): void
    {
        \Illuminate\Support\Facades\Mail::fake();

        $customer     = $this->customer();
        $subscription = app(SubscriptionService::class)->subscribe($customer, Subscription::TIER_GOLD);
        $other        = app(SubscriptionService::class)->subscribe($this->customer('other@example.test'), Subscription::TIER_DIAMOND);

        $this->actingAs($customer, 'customer')
            ->post(route('shop.account.subscription.claim-gift-card', $subscription), [
                'recipient_name'  => 'Alex',
                'recipient_email' => 'alex@example.test',
                'amount'               => 9999,
                'gift_card_expiry_months' => 1,
                'subscription_id'      => $other->id,
                'customer_id'          => $other->customer_id,
            ]);

        $card = \App\Models\GiftCard::sole();
        $this->assertSame('5.00', $card->initial_balance, "Gold's fixed amount must win, never the posted one");
        $this->assertTrue($card->expires_at->isSameDay(now()->addMonths(6)));
        $this->assertSame($customer->id, $card->purchased_by, 'Must be the authenticated owner, never a posted id');
    }

    public function test_the_gift_card_cannot_be_claimed_twice(): void
    {
        $customer     = $this->customer();
        $subscription = app(SubscriptionService::class)->subscribe($customer, Subscription::TIER_GOLD);
        app(SubscriptionService::class)->claimGiftCard($subscription);

        $this->actingAs($customer, 'customer')
            ->post(route('shop.account.subscription.claim-gift-card', $subscription))
            ->assertSessionHas('storefront_notice');

        $this->assertSame(1, \App\Models\SubscriptionPerkClaim::count());
    }

    public function test_a_customer_cannot_claim_another_customers_subscription(): void
    {
        $owner    = $this->customer('owner@example.test');
        $intruder = $this->customer('intruder@example.test');
        $subscription = app(SubscriptionService::class)->subscribe($owner, Subscription::TIER_GOLD);

        $this->actingAs($intruder, 'customer')
            ->post(route('shop.account.subscription.claim-gift-card', $subscription))
            ->assertForbidden();
    }

    // -------------------------------------------------------------- cancel

    public function test_a_customer_can_cancel_their_subscription(): void
    {
        $customer     = $this->customer();
        $subscription = app(SubscriptionService::class)->subscribe($customer, Subscription::TIER_SILVER);

        $this->actingAs($customer, 'customer')
            ->post(route('shop.account.subscription.cancel', $subscription))
            ->assertRedirect(route('shop.account.subscription'));

        $this->assertSame(Subscription::STATUS_CANCELLED, $subscription->fresh()->status);
    }

    public function test_a_customer_cannot_cancel_another_customers_subscription(): void
    {
        $owner    = $this->customer('owner@example.test');
        $intruder = $this->customer('intruder@example.test');
        $subscription = app(SubscriptionService::class)->subscribe($owner, Subscription::TIER_SILVER);

        $this->actingAs($intruder, 'customer')
            ->post(route('shop.account.subscription.cancel', $subscription))
            ->assertForbidden();

        $this->assertSame(Subscription::STATUS_ACTIVE, $subscription->fresh()->status);
    }
}
