<?php

namespace Tests\Feature;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Subscription;
use App\Services\Catalog\StoreCategory;
use App\Services\Storefront\CheckoutPerkEngine;
use App\Services\Storefront\StoreCreditLedger;
use App\Services\Storefront\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * What a subscriber's perks are worth against a basket.
 *
 * No checkout exists yet, so this tests the calculation on its own: the discount,
 * the store-credit auto-apply amount, and the points multiplier a future checkout
 * will call these for.
 */
class CheckoutPerkEngineTest extends TestCase
{
    use RefreshDatabase;

    private function customer(): Customer
    {
        return Customer::create(['name' => 'Sam', 'email' => 'sam@example.test', 'password' => 'a-long-enough-password']);
    }

    private function product(string $slug): Product
    {
        return Product::create([
            'slug'                  => $slug,
            'name'                  => $slug,
            'store_category'        => StoreCategory::GIFT_CARDS,
            'storefront_visibility' => StoreCategory::VISIBLE_GLOBALLY,
            'region_code'           => 'GLOBAL',
            'brand_name'            => 'amazon',
        ]);
    }

    private function cartWith(Customer $customer, array $lines): Cart
    {
        $cart = Cart::create(['session_token' => Str::random(40), 'customer_id' => $customer->id]);

        foreach ($lines as $i => [$price, $quantity]) {
            CartItem::create([
                'cart_id'    => $cart->id,
                'product_id' => $this->product('item-'.$i.'-'.Str::random(6))->id,
                'quantity'   => $quantity,
                'unit_price' => $price,
                'currency'   => 'USD',
            ]);
        }

        return $cart->fresh(['items']);
    }

    private function engine(): CheckoutPerkEngine
    {
        return app(CheckoutPerkEngine::class);
    }

    // ------------------------------------------------------------ discount

    public function test_a_non_subscriber_gets_no_discount(): void
    {
        $customer = $this->customer();
        $cart     = $this->cartWith($customer, [[100.00, 1]]);

        $result = $this->engine()->evaluate($customer, $cart);

        $this->assertSame(0, $result['discount_percent']);
        $this->assertSame(0.0, $result['discount_amount']);
        $this->assertSame(1.0, $result['points_multiplier']);
    }

    public function test_silver_gives_a_4_percent_discount(): void
    {
        $customer = $this->customer();
        app(SubscriptionService::class)->subscribe($customer, Subscription::TIER_SILVER);
        $cart = $this->cartWith($customer, [[100.00, 1]]);

        $result = $this->engine()->evaluate($customer, $cart);

        $this->assertSame(4, $result['discount_percent']);
        $this->assertSame(4.0, $result['discount_amount']);
        $this->assertSame(96.0, $result['after_discount']);
    }

    public function test_gold_gives_a_6_percent_discount(): void
    {
        $customer = $this->customer();
        app(SubscriptionService::class)->subscribe($customer, Subscription::TIER_GOLD);
        $cart = $this->cartWith($customer, [[100.00, 1]]);

        $result = $this->engine()->evaluate($customer, $cart);

        $this->assertSame(6, $result['discount_percent']);
        $this->assertSame(6.0, $result['discount_amount']);
    }

    public function test_diamond_gives_a_10_percent_discount(): void
    {
        $customer = $this->customer();
        app(SubscriptionService::class)->subscribe($customer, Subscription::TIER_DIAMOND);
        $cart = $this->cartWith($customer, [[100.00, 1]]);

        $result = $this->engine()->evaluate($customer, $cart);

        $this->assertSame(10, $result['discount_percent']);
        $this->assertSame(10.0, $result['discount_amount']);
    }

    /** Only the five highest-priced lines are discounted, cheapest excluded. */
    public function test_the_discount_only_covers_the_top_five_lines(): void
    {
        $customer = $this->customer();
        app(SubscriptionService::class)->subscribe($customer, Subscription::TIER_DIAMOND);

        // Six lines of 10.00 each; the discount should only ever cover five of them.
        $cart = $this->cartWith($customer, array_fill(0, 6, [10.00, 1]));

        $result = $this->engine()->evaluate($customer, $cart);

        $this->assertCount(5, $result['discounted_item_ids']);
        $this->assertSame(5.0, $result['discount_amount']); // 5 lines * 10.00 * 10%
    }

    public function test_a_cancelled_subscription_gives_no_discount(): void
    {
        $customer     = $this->customer();
        $subscription = app(SubscriptionService::class)->subscribe($customer, Subscription::TIER_DIAMOND);
        app(SubscriptionService::class)->cancel($subscription);

        $cart   = $this->cartWith($customer, [[100.00, 1]]);
        $result = $this->engine()->evaluate($customer, $cart);

        $this->assertSame(0, $result['discount_percent']);
    }

    // -------------------------------------------------------- store credit

    public function test_store_credit_auto_applies_up_to_what_is_owed(): void
    {
        $customer = $this->customer();
        app(StoreCreditLedger::class)->grant($customer, 15.00, 'USD', 'subscription_signup');

        $cart   = $this->cartWith($customer, [[100.00, 1]]);
        $result = $this->engine()->evaluate($customer, $cart);

        $this->assertSame(15.0, $result['store_credit_available']);
        $this->assertSame(15.0, $result['store_credit_applicable']);
        $this->assertSame(85.0, $result['amount_due']);
    }

    /** Credit cannot make the order come to less than zero. */
    public function test_store_credit_is_capped_at_the_amount_owed(): void
    {
        $customer = $this->customer();
        app(StoreCreditLedger::class)->grant($customer, 500.00, 'USD', 'subscription_signup');

        $cart   = $this->cartWith($customer, [[20.00, 1]]);
        $result = $this->engine()->evaluate($customer, $cart);

        $this->assertSame(20.0, $result['store_credit_applicable']);
        $this->assertSame(0.0, $result['amount_due']);
    }

    public function test_applying_store_credit_actually_spends_it(): void
    {
        $customer = $this->customer();
        app(StoreCreditLedger::class)->grant($customer, 15.00, 'USD', 'subscription_signup');

        $taken = $this->engine()->applyStoreCredit($customer, 15.00, 'USD', 'order-1');

        $this->assertSame(15.0, $taken);
        $this->assertSame(0.0, app(StoreCreditLedger::class)->balance($customer, 'USD'));
    }

    // ----------------------------------------------------------- points

    public function test_the_points_multiplier_matches_gold(): void
    {
        $customer = $this->customer();
        app(SubscriptionService::class)->subscribe($customer, Subscription::TIER_GOLD);

        $cart   = $this->cartWith($customer, [[100.00, 1]]);
        $result = $this->engine()->evaluate($customer, $cart);

        $this->assertSame(2.0, $result['points_multiplier']);
    }

    public function test_the_points_multiplier_matches_diamond(): void
    {
        $customer = $this->customer();
        app(SubscriptionService::class)->subscribe($customer, Subscription::TIER_DIAMOND);

        $cart   = $this->cartWith($customer, [[100.00, 1]]);
        $result = $this->engine()->evaluate($customer, $cart);

        $this->assertSame(3.0, $result['points_multiplier']);
    }

    /** Points are earned on the amount after the discount, not the raw subtotal. */
    public function test_points_are_eligible_on_the_amount_after_discount(): void
    {
        $customer = $this->customer();
        app(SubscriptionService::class)->subscribe($customer, Subscription::TIER_SILVER);

        $cart   = $this->cartWith($customer, [[100.00, 1]]);
        $result = $this->engine()->evaluate($customer, $cart);

        $this->assertSame(96.0, $result['points_eligible_amount']);
    }

    public function test_awarding_points_uses_the_subscriber_multiplier(): void
    {
        config(['loyalty.points_per_unit_spent' => 5]);

        $customer = $this->customer();
        app(SubscriptionService::class)->subscribe($customer, Subscription::TIER_GOLD);

        $entry = $this->engine()->awardPoints($customer, 100.00, 2.0, 'order-1');

        $this->assertSame(1000, $entry->points); // 100 * 5 * 2
    }
}
