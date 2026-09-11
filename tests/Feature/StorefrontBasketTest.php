<?php

namespace Tests\Feature;

use App\Mail\AccountVerificationOtp;
use App\Mail\LoginOtp;
use App\Models\Customer;
use App\Models\Product;
use App\Models\SupplierProductOffer;
use App\Services\Catalog\StoreCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * The basket, and shopper accounts.
 *
 * Two rules carry most of the weight here.
 *
 * A basket belongs to a session before it belongs to anyone, so someone can fill one
 * and decide about registering afterwards. Signing in adopts what they already had:
 * emptying it at the login screen is how a sale becomes an abandoned cart.
 *
 * And the catalogue rules apply to the basket too. A form post is not bound by what a
 * page happened to render, so a product a shopper may not buy cannot be added by
 * posting its slug — otherwise the region rules would hold everywhere except the one
 * place money changes hands.
 */
class StorefrontBasketTest extends TestCase
{
    use RefreshDatabase;

    private function product(array $attributes = []): Product
    {
        $product = Product::create(array_merge([
            'slug'                  => 'amazon-50-eur',
            'name'                  => 'Amazon 50 EUR',
            'store_category'        => StoreCategory::GIFT_CARDS,
            'storefront_visibility' => StoreCategory::VISIBLE_GLOBALLY,
            'region_code'           => 'GLOBAL',
            'brand_name'            => 'amazon',
        ], $attributes));

        if (($attributes['stocked'] ?? true) !== false) {
            SupplierProductOffer::create([
                'product_id' => $product->id, 'supplier_key' => 'relograde',
                'supplier_sku' => $product->slug, 'cost_price' => 40.0,
                'cost_price_usd' => 40.0, 'currency' => 'EUR', 'stock_available' => true,
            ]);
        }

        return $product;
    }

    // ------------------------------------------------------------- adding

    public function test_a_product_can_be_added_to_the_basket(): void
    {
        $this->product();

        $this->post(route('shop.basket.add', 'amazon-50-eur'))->assertRedirect(route('shop.basket'));

        $this->get(route('shop.basket'))
            ->assertOk()
            ->assertSee('Amazon 50 EUR');
    }

    public function test_adding_the_same_product_twice_increases_the_quantity(): void
    {
        $this->product();

        $this->post(route('shop.basket.add', 'amazon-50-eur'));
        $this->post(route('shop.basket.add', 'amazon-50-eur'), ['quantity' => 2]);

        $this->assertSame(3, \App\Models\CartItem::sum('quantity'));
        $this->assertSame(1, \App\Models\CartItem::count(), 'One line per product, not one per click');
    }

    /**
     * The rule that stops the basket being a way around the catalogue.
     *
     * A page can sit open across a region change, and a post carries whatever slug it
     * was rendered with. The visibility rules are applied again here.
     */
    public function test_a_product_outside_the_shoppers_region_cannot_be_added(): void
    {
        $this->product([
            'slug'                  => 'amazon-50-de',
            'storefront_visibility' => StoreCategory::VISIBLE_IN_REGION,
            'region_code'           => 'DE',
        ]);

        $this->post(route('shop.basket.add', 'amazon-50-de'));

        $this->assertSame(0, \App\Models\CartItem::count());
    }

    public function test_that_same_product_can_be_added_once_the_region_matches(): void
    {
        $this->product([
            'slug'                  => 'amazon-50-de',
            'storefront_visibility' => StoreCategory::VISIBLE_IN_REGION,
            'region_code'           => 'DE',
        ]);

        $this->post(route('shop.region'), ['region' => 'DE']);
        $this->post(route('shop.basket.add', 'amazon-50-de'));

        $this->assertSame(1, \App\Models\CartItem::count());
    }

    /** Nothing out of stock goes in, since nothing would come out. */
    public function test_an_out_of_stock_product_cannot_be_added(): void
    {
        $this->product(['stocked' => false]);

        $this->post(route('shop.basket.add', 'amazon-50-eur'));

        $this->assertSame(0, \App\Models\CartItem::count());
    }

    // ------------------------------------------------------------ changing

    public function test_a_quantity_can_be_changed(): void
    {
        $this->product();
        $this->post(route('shop.basket.add', 'amazon-50-eur'));

        $item = \App\Models\CartItem::first();

        $this->post(route('shop.basket.update', $item->id), ['quantity' => 4]);

        $this->assertSame(4, $item->fresh()->quantity);
    }

    /** Setting a quantity to zero is how someone removes a line without hunting for a button. */
    public function test_a_quantity_of_zero_removes_the_line(): void
    {
        $this->product();
        $this->post(route('shop.basket.add', 'amazon-50-eur'));

        $this->post(route('shop.basket.update', \App\Models\CartItem::first()->id), ['quantity' => 0]);

        $this->assertSame(0, \App\Models\CartItem::count());
    }

    public function test_a_line_can_be_removed(): void
    {
        $this->product();
        $this->post(route('shop.basket.add', 'amazon-50-eur'));

        $this->delete(route('shop.basket.remove', \App\Models\CartItem::first()->id));

        $this->assertSame(0, \App\Models\CartItem::count());
    }

    // -------------------------------------------------------------- price

    /**
     * The basket holds what the shopper was shown.
     *
     * A line storing only a product id would reprice itself whenever a supplier moved,
     * so the basket would quietly disagree with the page it was filled from.
     */
    public function test_a_line_keeps_the_price_it_was_added_at(): void
    {
        $product = $this->product();
        $this->post(route('shop.basket.add', 'amazon-50-eur'));

        $before = \App\Models\CartItem::first()->unit_price;

        $product->supplierOffers()->update(['cost_price' => 80.0, 'cost_price_usd' => 80.0]);

        $this->assertSame($before, \App\Models\CartItem::first()->unit_price);
    }

    /**
     * A basket in two currencies has no single total.
     *
     * Converting at a rate we may not hold is the last thing to invent on a number
     * someone is about to pay, so it says so instead.
     */
    public function test_a_mixed_currency_basket_reports_no_total(): void
    {
        $this->product();
        $this->post(route('shop.basket.add', 'amazon-50-eur'));

        \App\Models\CartItem::first()->update(['currency' => 'USD']);

        $other = $this->product(['slug' => 'netflix-25', 'name' => 'Netflix 25 EUR']);
        $this->post(route('shop.basket.add', 'netflix-25'));

        $this->get(route('shop.basket'))
            ->assertOk()
            ->assertSee('more than one currency');
    }

    // ---------------------------------------------------------- the basket

    /** A basket that can no longer be bought says so rather than silently emptying. */
    public function test_a_line_that_is_no_longer_available_is_flagged(): void
    {
        $this->product();
        $this->post(route('shop.basket.add', 'amazon-50-eur'));

        Product::first()->supplierOffers()->update(['stock_available' => false]);

        $this->get(route('shop.basket'))
            ->assertOk()
            ->assertSee('gone out of stock');
    }

    // ---------------------------------------------------------- accounts

    /**
     * Registering no longer signs a shopper straight in — see
     * AccountController::startTwoFactorChallenge(). A valid submission emails
     * a 6-digit code and holds the session pending until /verify-2fa confirms
     * it, at which point the account is authenticated (and, being a fresh
     * registration, marked verified and handed a set of recovery codes).
     */
    public function test_a_shopper_can_register_and_must_verify_a_code_before_being_signed_in(): void
    {
        Mail::fake();

        $this->post(route('shop.register'), [
            'name'                  => 'Sam Shopper',
            'email'                 => 'sam@example.test',
            'password'              => 'a-long-enough-password',
            'password_confirmation' => 'a-long-enough-password',
        ])->assertRedirect(route('shop.2fa.verify'));

        $this->assertGuest('customer');

        $this->post(route('shop.2fa.verify'), ['code' => $this->capturedOtpCode(AccountVerificationOtp::class)])
            ->assertRedirect(route('shop.account.recovery-codes'));

        $this->assertAuthenticatedAs(Customer::first(), 'customer');
        $this->assertNotNull(Customer::first()->email_verified_at);
    }

    /**
     * The basket comes with them.
     *
     * Someone fills a basket, then registers to pay. Losing it at that moment is the
     * most expensive place to lose it. Adoption now happens once 2FA clears, not at
     * the register() submission itself.
     */
    public function test_registering_keeps_the_basket_that_was_already_filled(): void
    {
        Mail::fake();

        $this->product();
        $this->post(route('shop.basket.add', 'amazon-50-eur'));

        $this->post(route('shop.register'), [
            'name'                  => 'Sam Shopper',
            'email'                 => 'sam@example.test',
            'password'              => 'a-long-enough-password',
            'password_confirmation' => 'a-long-enough-password',
        ]);

        $this->post(route('shop.2fa.verify'), ['code' => $this->capturedOtpCode(AccountVerificationOtp::class)]);

        $this->assertSame(1, \App\Models\CartItem::count());
        $this->assertNotNull(\App\Models\Cart::whereNotNull('customer_id')->first());
    }

    public function test_signing_in_adopts_a_guest_basket(): void
    {
        Mail::fake();

        Customer::create(['name' => 'Sam', 'email' => 'sam@example.test', 'password' => 'a-long-enough-password']);

        $this->product();
        $this->post(route('shop.basket.add', 'amazon-50-eur'));

        $this->post(route('shop.login'), ['email' => 'sam@example.test', 'password' => 'a-long-enough-password'])
            ->assertRedirect(route('shop.2fa.verify'));

        $this->post(route('shop.2fa.verify'), ['code' => $this->capturedOtpCode(LoginOtp::class)])
            ->assertRedirect(route('shop.account'));

        $this->assertSame(1, \App\Models\Cart::whereNotNull('customer_id')->first()->items()->count());
    }

    /** Pulls the plaintext code off the one Mailable of this class that Mail::fake() captured. */
    private function capturedOtpCode(string $mailableClass): string
    {
        $code = null;

        Mail::assertSent($mailableClass, function ($mail) use (&$code) {
            $code = $mail->code;

            return true;
        });

        return $code;
    }

    /**
     * One message for a wrong password and an unknown address alike, so the form
     * cannot be used to find out who has an account here.
     */
    public function test_a_failed_sign_in_does_not_say_which_part_was_wrong(): void
    {
        Customer::create(['name' => 'Sam', 'email' => 'sam@example.test', 'password' => 'a-long-enough-password']);

        $this->from(route('shop.login'))
            ->post(route('shop.login'), ['email' => 'sam@example.test', 'password' => 'wrong-password'])
            ->assertSessionHasErrors(['email' => 'Those details do not match an account.']);

        $this->from(route('shop.login'))
            ->post(route('shop.login'), ['email' => 'nobody@example.test', 'password' => 'wrong-password'])
            ->assertSessionHasErrors(['email' => 'Those details do not match an account.']);
    }

    public function test_the_account_page_needs_a_signed_in_shopper(): void
    {
        $this->get(route('shop.account'))->assertRedirect();
    }

    /**
     * Shoppers and staff are separate.
     *
     * A staff login must not open the shop account, and vice versa: they are
     * different guards over different tables precisely so a policy mistake cannot
     * hand a shopper the supplier credentials.
     */
    public function test_a_staff_login_does_not_grant_a_shopper_account(): void
    {
        $staff = \App\Models\User::factory()->create(['role' => \App\Models\User::ROLE_ADMIN]);

        $this->actingAs($staff)->get(route('shop.account'))->assertRedirect();
    }

    public function test_a_shopper_can_sign_out(): void
    {
        $customer = Customer::create(['name' => 'Sam', 'email' => 'sam@example.test', 'password' => 'a-long-enough-password']);

        $this->actingAs($customer, 'customer')
            ->post(route('shop.logout'))
            ->assertRedirect(route('shop.home'));

        $this->assertGuest('customer');
    }
}
