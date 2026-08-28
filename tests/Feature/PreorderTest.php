<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\MarketplaceListing;
use App\Models\Preorder;
use App\Models\Product;
use App\Models\SupplierProductOffer;
use App\Services\Catalog\StoreCategory;
use App\Services\Storefront\PreorderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Pre-orders.
 *
 * The client's ask: reserve titles before launch, follow the catalogue filters, push
 * to the storefront automatically on release, and fulfil what was reserved.
 *
 * The rule that shapes it: a reservation holds its price. Today's price for tomorrow's
 * release is the entire promise, so nothing recalculates it at launch.
 *
 * And a pre-order never reaches a marketplace. Unreleased titles used to be dropped
 * at import for that reason, which made pre-orders impossible; they are imported and
 * flagged now, and the listing job refuses them instead.
 */
class PreorderTest extends TestCase
{
    use RefreshDatabase;

    private function service(): PreorderService
    {
        return app(PreorderService::class);
    }

    private function customer(string $email = 'sam@example.test'): Customer
    {
        return Customer::create(['name' => 'Sam', 'email' => $email, 'password' => 'a-long-enough-password']);
    }

    private function upcoming(array $attributes = []): Product
    {
        $product = Product::create(array_merge([
            'slug'                  => 'unreleased-game',
            'name'                  => 'Unreleased Game',
            'store_category'        => StoreCategory::GAME_KEYS,
            'storefront_visibility' => StoreCategory::VISIBLE_GLOBALLY,
            'region_code'           => 'GLOBAL',
            'is_preorder'           => true,
            'release_date'          => now()->addMonth()->toDateString(),
        ], $attributes));

        SupplierProductOffer::create([
            'product_id' => $product->id, 'supplier_key' => 'keybin', 'supplier_sku' => $product->slug,
            'cost_price' => 40.0, 'cost_price_usd' => 40.0, 'currency' => 'EUR', 'stock_available' => true,
        ]);

        return $product;
    }

    // ---------------------------------------------------------- reserving

    public function test_a_customer_can_reserve_an_upcoming_title(): void
    {
        $this->upcoming();
        $customer = $this->customer();

        $preorder = $this->service()->reserve($customer, 'unreleased-game');

        $this->assertNotNull($preorder);
        $this->assertSame(Preorder::STATUS_RESERVED, $preorder->status);
        $this->assertStringStartsWith('PRE-', $preorder->reference);
    }

    /** A title already on sale is not a pre-order. */
    public function test_a_released_title_cannot_be_reserved(): void
    {
        $this->upcoming(['is_preorder' => false]);

        $this->assertNull($this->service()->reserve($this->customer(), 'unreleased-game'));
    }

    /** The catalogue rules apply here too: a pre-order is not a way around them. */
    public function test_a_title_outside_the_shoppers_region_cannot_be_reserved(): void
    {
        $this->upcoming([
            'storefront_visibility' => StoreCategory::VISIBLE_IN_REGION,
            'region_code'           => 'DE',
        ]);

        $this->assertNull($this->service()->reserve($this->customer(), 'unreleased-game'));
    }

    /** One reservation per title. A second click adjusts it rather than duplicating it. */
    public function test_reserving_twice_adjusts_the_same_reservation(): void
    {
        $this->upcoming();
        $customer = $this->customer();

        $this->service()->reserve($customer, 'unreleased-game');
        $this->service()->reserve($customer, 'unreleased-game', 3);

        $this->assertSame(1, Preorder::count());
        $this->assertSame(3, Preorder::first()->quantity);
    }

    /**
     * The promise being made.
     *
     * Today's price for tomorrow's release, so a supplier moving between reservation
     * and launch must not change what the customer agreed to.
     */
    public function test_a_reservation_holds_the_price_it_was_taken_at(): void
    {
        $product  = $this->upcoming();
        $customer = $this->customer();

        $preorder = $this->service()->reserve($customer, 'unreleased-game');
        $agreed   = $preorder->unit_price;

        $product->supplierOffers()->update(['cost_price' => 90.0, 'cost_price_usd' => 90.0]);
        $this->service()->reserve($customer, 'unreleased-game', 2);

        $this->assertSame($agreed, Preorder::first()->unit_price);
    }

    public function test_a_reservation_can_be_cancelled(): void
    {
        $this->upcoming();
        $customer = $this->customer();
        $preorder = $this->service()->reserve($customer, 'unreleased-game');

        $this->assertTrue($this->service()->cancel($customer, $preorder->reference));
        $this->assertSame(Preorder::STATUS_CANCELLED, $preorder->fresh()->status);
    }

    public function test_a_customer_cannot_cancel_someone_elses_reservation(): void
    {
        $this->upcoming();
        $preorder = $this->service()->reserve($this->customer(), 'unreleased-game');

        $this->assertFalse($this->service()->cancel($this->customer('other@example.test'), $preorder->reference));
        $this->assertSame(Preorder::STATUS_RESERVED, $preorder->fresh()->status);
    }

    // ----------------------------------------------------------- releasing

    /** The client's ask: released titles push to the storefront by themselves. */
    public function test_a_title_goes_on_general_sale_when_its_date_arrives(): void
    {
        $product = $this->upcoming(['release_date' => now()->subDay()->toDateString()]);

        $this->service()->releaseDueTitles();

        $this->assertFalse((bool) $product->fresh()->is_preorder);
    }

    public function test_a_title_with_a_future_date_stays_a_preorder(): void
    {
        $product = $this->upcoming(['release_date' => now()->addMonth()->toDateString()]);

        $this->service()->releaseDueTitles();

        $this->assertTrue((bool) $product->fresh()->is_preorder);
    }

    /**
     * Reservations become ready, not fulfilled.
     *
     * Nothing has been paid for and no key has been sent, so calling one delivered
     * would be a lie in the one place it matters.
     */
    public function test_reservations_become_ready_on_release(): void
    {
        $this->upcoming(['release_date' => now()->subDay()->toDateString()]);
        $preorder = $this->service()->reserve($this->customer(), 'unreleased-game');

        $result = $this->service()->releaseDueTitles();

        $this->assertSame(1, $result['released']);
        $this->assertSame(1, $result['reservations']);
        $this->assertSame(Preorder::STATUS_READY, $preorder->fresh()->status);
        $this->assertNotNull($preorder->fresh()->released_at);
    }

    /** A cancelled reservation is not resurrected by the release. */
    public function test_a_cancelled_reservation_stays_cancelled(): void
    {
        $this->upcoming(['release_date' => now()->subDay()->toDateString()]);
        $customer = $this->customer();
        $preorder = $this->service()->reserve($customer, 'unreleased-game');
        $this->service()->cancel($customer, $preorder->reference);

        $this->service()->releaseDueTitles();

        $this->assertSame(Preorder::STATUS_CANCELLED, $preorder->fresh()->status);
    }

    public function test_the_release_command_runs(): void
    {
        $product = $this->upcoming(['release_date' => now()->subDay()->toDateString()]);

        $this->artisan('preorders:release')->assertExitCode(0);

        $this->assertFalse((bool) $product->fresh()->is_preorder);
    }

    // -------------------------------------------------------- marketplaces

    /**
     * The reason unreleased titles used to be dropped at import.
     *
     * A marketplace buyer expects a key immediately, so selling one that does not
     * exist is a dispute rather than a sale. They are imported now, and refused here
     * instead, which keeps the marketplaces exactly as they were.
     */
    public function test_a_preorder_is_never_listed_on_a_marketplace(): void
    {
        $product = $this->upcoming();

        MarketplaceListing::create([
            'product_id'  => $product->id,
            'marketplace' => MarketplaceListing::MARKETPLACE_G2G,
            'is_enabled'  => true,
            'status'      => MarketplaceListing::STATUS_LISTED,
        ]);

        // The job returns before touching G2G. Nothing to assert against an API that
        // is never called, so the absence of a mapping is the observable outcome.
        (new \App\Jobs\SyncProductToG2GJob($product))->handle(app(\App\Services\G2GService::class));

        $this->assertSame(0, \App\Models\G2GProductMapping::where('product_id', $product->id)->count());
    }

    // -------------------------------------------------------------- screen

    public function test_the_preorder_page_lists_upcoming_titles(): void
    {
        $this->upcoming();

        $this->get(route('shop.preorders'))
            ->assertOk()
            ->assertSee('Unreleased Game')
            ->assertSee('Releases');
    }

    /** A pre-order does not appear in the ordinary category listing. */
    public function test_an_upcoming_title_is_not_mixed_into_the_shop(): void
    {
        $this->upcoming();

        $this->get(route('shop.category', StoreCategory::GAME_KEYS))
            ->assertOk()
            ->assertDontSee('Unreleased Game');
    }

    public function test_reserving_needs_a_signed_in_customer(): void
    {
        $this->upcoming();

        $this->post(route('shop.preorders.reserve', 'unreleased-game'))->assertRedirect(route('shop.login'));
    }

    public function test_a_signed_in_customer_can_reserve_from_the_page(): void
    {
        $this->upcoming();

        $this->actingAs($this->customer(), 'customer')
            ->post(route('shop.preorders.reserve', 'unreleased-game'))
            ->assertRedirect();

        $this->assertSame(1, Preorder::count());
    }
}
