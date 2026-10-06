<?php

namespace Tests\Feature;

use App\Mail\GiftCardPurchased;
use App\Models\Customer;
use App\Models\GiftCard;
use App\Models\StoreCredit;
use App\Models\Subscription;
use App\Models\SubscriptionPerkClaim;
use App\Services\Storefront\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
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

    /** B: Diamond self-claim still creates a $10 gift card. */
    public function test_diamond_self_claim_creates_a_10_gift_card(): void
    {
        $customer     = $this->customer();
        $subscription = $this->service()->subscribe($customer, Subscription::TIER_DIAMOND);

        $issued = $this->service()->claimGiftCard($subscription);

        $this->assertSame('10.00', $issued['card']->initial_balance);
        $this->assertNull($issued['card']->recipient_email, 'A self-claim must not carry any recipient info');
    }

    /** G: the expiry is still the tier's 6 months, for a self-claim. */
    public function test_a_self_claimed_gift_card_still_expires_after_6_months(): void
    {
        $customer     = $this->customer();
        $subscription = $this->service()->subscribe($customer, Subscription::TIER_GOLD);

        $issued = $this->service()->claimGiftCard($subscription);

        $this->assertTrue($issued['card']->expires_at->isSameDay(now()->addMonths(6)));
    }

    // ----------------------------------------------- gift claim, sent to a friend

    /** C: Gold can send its $5 gift card to a recipient instead of keeping it. */
    public function test_gold_can_send_its_gift_card_to_a_recipient(): void
    {
        Mail::fake();

        $customer     = $this->customer();
        $subscription = $this->service()->subscribe($customer, Subscription::TIER_GOLD);

        $issued = $this->service()->claimGiftCard($subscription, [
            'name'  => 'Alex Friend',
            'email' => 'alex@example.test',
        ]);

        $this->assertSame('5.00', $issued['card']->initial_balance);
        $this->assertSame('alex@example.test', $issued['card']->recipient_email);
    }

    /** D: Diamond can send its $10 gift card to a recipient. */
    public function test_diamond_can_send_its_gift_card_to_a_recipient(): void
    {
        Mail::fake();

        $customer     = $this->customer();
        $subscription = $this->service()->subscribe($customer, Subscription::TIER_DIAMOND);

        $issued = $this->service()->claimGiftCard($subscription, [
            'name'  => 'Alex Friend',
            'email' => 'alex@example.test',
        ]);

        $this->assertSame('10.00', $issued['card']->initial_balance);
        $this->assertSame('alex@example.test', $issued['card']->recipient_email);
    }

    /** E: recipient name/email/message are stored correctly on the card. */
    public function test_recipient_name_email_and_message_are_stored(): void
    {
        Mail::fake();

        $customer     = $this->customer();
        $subscription = $this->service()->subscribe($customer, Subscription::TIER_GOLD);

        $issued = $this->service()->claimGiftCard($subscription, [
            'name'    => 'Alex Friend',
            'email'   => 'alex@example.test',
            'message' => 'Happy birthday!',
        ]);

        $card = GiftCard::findOrFail($issued['card']->id);
        $this->assertSame('Alex Friend', $card->recipient_name);
        $this->assertSame('alex@example.test', $card->recipient_email);
        $this->assertSame('Happy birthday!', $card->gift_message);
        $this->assertSame($customer->id, $card->purchased_by, 'The card still belongs to the subscriber as its issuer');
    }

    /** F: sending to a recipient triggers the same email purchaseForRecipient() already sends. */
    public function test_sending_to_a_recipient_emails_them_the_code(): void
    {
        Mail::fake();

        $customer     = $this->customer();
        $subscription = $this->service()->subscribe($customer, Subscription::TIER_GOLD);

        $issued = $this->service()->claimGiftCard($subscription, [
            'name'  => 'Alex Friend',
            'email' => 'alex@example.test',
        ]);

        Mail::assertSent(GiftCardPurchased::class, fn ($mail) => $mail->hasTo('alex@example.test') && $mail->code === $issued['code']);
    }

    /** G: the expiry is still the tier's 6 months, even when sent to a recipient. */
    public function test_a_recipient_gift_card_still_expires_after_6_months(): void
    {
        Mail::fake();

        $customer     = $this->customer();
        $subscription = $this->service()->subscribe($customer, Subscription::TIER_DIAMOND);

        $issued = $this->service()->claimGiftCard($subscription, ['name' => 'Alex', 'email' => 'alex@example.test']);

        $this->assertTrue($issued['card']->expires_at->isSameDay(now()->addMonths(6)));
    }

    /** H: the request cannot inflate the amount, however it is smuggled in. */
    public function test_the_claimed_amount_cannot_be_manipulated_via_the_recipient_array(): void
    {
        Mail::fake();

        $customer     = $this->customer();
        $subscription = $this->service()->subscribe($customer, Subscription::TIER_GOLD);

        $issued = $this->service()->claimGiftCard($subscription, [
            'name'   => 'Alex',
            'email'  => 'alex@example.test',
            'amount' => 9999,
        ]);

        $this->assertSame('5.00', $issued['card']->initial_balance, "Gold's fixed $5 must win over anything else passed in");
    }

    /** I: the same for expiry -- only the tier's own config decides it. */
    public function test_the_expiry_cannot_be_manipulated_via_the_recipient_array(): void
    {
        Mail::fake();

        $customer     = $this->customer();
        $subscription = $this->service()->subscribe($customer, Subscription::TIER_GOLD);

        $issued = $this->service()->claimGiftCard($subscription, [
            'name'                 => 'Alex',
            'email'                => 'alex@example.test',
            'gift_card_expiry_months' => 1,
            'validForMonths'          => 1,
        ]);

        $this->assertTrue($issued['card']->expires_at->isSameDay(now()->addMonths(6)));
    }

    // -------------------------------------------------- double-claim combinations

    /** J: self, then self again -- already covered by test_the_claimable_gift_card_can_only_be_claimed_once, pinned again here for the audit's lettering. */
    public function test_double_claim_self_then_self_is_rejected(): void
    {
        $customer     = $this->customer();
        $subscription = $this->service()->subscribe($customer, Subscription::TIER_GOLD);

        $this->service()->claimGiftCard($subscription);
        $second = $this->service()->claimGiftCard($subscription);

        $this->assertNull($second);
        $this->assertSame(1, SubscriptionPerkClaim::count());
    }

    /** K: claimed for self first, a later attempt to send it to a recipient must still be rejected. */
    public function test_double_claim_self_then_recipient_is_rejected(): void
    {
        Mail::fake();

        $customer     = $this->customer();
        $subscription = $this->service()->subscribe($customer, Subscription::TIER_GOLD);

        $this->service()->claimGiftCard($subscription);
        $second = $this->service()->claimGiftCard($subscription, ['name' => 'Alex', 'email' => 'alex@example.test']);

        $this->assertNull($second);
        $this->assertSame(1, SubscriptionPerkClaim::count());
        $this->assertSame(1, GiftCard::count(), 'No second card may be issued');
        Mail::assertNothingSent();
    }

    /** L: sent to a recipient first, a later self-claim attempt must still be rejected. */
    public function test_double_claim_recipient_then_self_is_rejected(): void
    {
        Mail::fake();

        $customer     = $this->customer();
        $subscription = $this->service()->subscribe($customer, Subscription::TIER_GOLD);

        $this->service()->claimGiftCard($subscription, ['name' => 'Alex', 'email' => 'alex@example.test']);
        $second = $this->service()->claimGiftCard($subscription);

        $this->assertNull($second);
        $this->assertSame(1, SubscriptionPerkClaim::count());
        $this->assertSame(1, GiftCard::count());
    }

    /** M: the existing SubscriptionPerkClaim record is still created, for the recipient path too. */
    public function test_a_perk_claim_record_is_created_when_sent_to_a_recipient(): void
    {
        Mail::fake();

        $customer     = $this->customer();
        $subscription = $this->service()->subscribe($customer, Subscription::TIER_GOLD);

        $issued = $this->service()->claimGiftCard($subscription, ['name' => 'Alex', 'email' => 'alex@example.test']);

        $this->assertDatabaseHas('subscription_perk_claims', [
            'subscription_id' => $subscription->id,
            'perk_type'       => SubscriptionPerkClaim::PERK_GIFT_CARD,
            'gift_card_id'    => $issued['card']->id,
        ]);
    }

    /** N: nothing here ever reaches out for a payment -- no outbound HTTP call is made at all. */
    public function test_claiming_and_sending_makes_no_outbound_payment_call(): void
    {
        Mail::fake();
        Http::preventStrayRequests();
        Http::fake();

        $customer     = $this->customer();
        $subscription = $this->service()->subscribe($customer, Subscription::TIER_GOLD);

        $this->service()->claimGiftCard($subscription, ['name' => 'Alex', 'email' => 'alex@example.test']);

        Http::assertNothingSent();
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
