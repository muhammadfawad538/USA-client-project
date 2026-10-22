<?php

namespace Tests\Feature;

use App\Jobs\SyncProductToG2AJob;
use App\Jobs\SyncProductToG2GJob;
use App\Models\MarketplaceListing;
use App\Models\Product;
use App\Models\SupplierProductOffer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Keeping a live listing in step with its supplier.
 *
 * The catalogue sync keeps costs current and the pricing engine turns them into a
 * sell price, but nothing carried that back to a listing unless somebody opened the
 * product and pressed sync. A listing kept advertising the price it was created at,
 * however far the supplier had moved.
 *
 * The drift costs money both ways. A supplier price that rose leaves us selling below
 * cost, which the order preflight catches — but only after a customer has paid and is
 * waiting. A supplier price that fell leaves us needlessly expensive, which nothing
 * catches at all because it just looks like fewer sales.
 */
class ListingRefreshTest extends TestCase
{
    use RefreshDatabase;

    private function product(float $cost = 10.00): Product
    {
        $product = Product::create([
            'slug'                => 'amazon-50-eur',
            'name'                => 'Amazon 50 EUR',
            'face_value_amount'   => 50.00,
            'face_value_currency' => 'EUR',
        ]);

        SupplierProductOffer::create([
            'product_id'      => $product->id,
            'supplier_key'    => 'relograde',
            'supplier_sku'    => 'amazon-50',
            'cost_price'      => $cost,
            'cost_price_usd'  => $cost,
            'currency'        => 'EUR',
            'stock_available' => true,
        ]);

        return $product;
    }

    private function listing(Product $product, array $overrides = []): MarketplaceListing
    {
        return MarketplaceListing::create(array_merge([
            'product_id'      => $product->id,
            'marketplace'     => MarketplaceListing::MARKETPLACE_G2G,
            'is_enabled'      => true,
            'status'          => MarketplaceListing::STATUS_LISTED,
            'listed_price'    => 12.00,
            'listed_currency' => 'EUR',
            'last_pushed_at'  => now()->subDay(),
        ], $overrides));
    }

    /** A supplier price that moved means the listing is advertising the wrong number. */
    public function test_a_changed_price_queues_a_re_push(): void
    {
        Queue::fake();

        $product = $this->product(cost: 30.00);   // well away from the listed 12.00
        $this->listing($product);

        $this->artisan('listings:refresh')->assertExitCode(0);

        Queue::assertPushed(SyncProductToG2GJob::class);
    }

    /** A listing that still matches is left alone, which is what keeps this cheap. */
    public function test_an_unchanged_listing_is_not_re_pushed(): void
    {
        Queue::fake();

        $product = $this->product(cost: 10.00);
        $priced  = app(\App\Services\Pricing\PricingEngine::class)->price($product);

        $this->listing($product, ['listed_price' => $priced->listPrice]);

        $this->artisan('listings:refresh');

        Queue::assertNothingPushed();
    }

    /** A product nothing supplies should not still be on sale. */
    public function test_a_listing_with_no_supplier_stock_is_flagged(): void
    {
        Queue::fake();

        $product = $this->product();
        $product->supplierOffers()->update(['stock_available' => false]);
        $this->listing($product);

        $this->artisan('listings:refresh')
            ->expectsOutputToContain('no supplier stock')
            ->assertExitCode(0);

        Queue::assertPushed(SyncProductToG2GJob::class);
    }

    /**
     * The retail currency changed to EUR on 21 Aug, and every listing pushed before
     * that was still advertising its old one. A price comparison alone misses it.
     */
    public function test_a_changed_currency_queues_a_re_push(): void
    {
        Queue::fake();

        $product = $this->product(cost: 10.00);
        $priced  = app(\App\Services\Pricing\PricingEngine::class)->price($product);

        $this->listing($product, ['listed_price' => $priced->listPrice, 'listed_currency' => 'USD']);

        $this->artisan('listings:refresh');

        Queue::assertPushed(SyncProductToG2GJob::class);
    }

    /** Nothing is pushed for a marketplace the operator has not enabled. */
    public function test_a_disabled_listing_is_left_alone(): void
    {
        Queue::fake();

        $product = $this->product(cost: 30.00);
        $this->listing($product, ['is_enabled' => false]);

        $this->artisan('listings:refresh');

        Queue::assertNothingPushed();
    }

    /** Nor for one an operator has deliberately paused. */
    public function test_a_paused_listing_is_left_alone(): void
    {
        Queue::fake();

        $product = $this->product(cost: 30.00);
        $this->listing($product, ['status' => MarketplaceListing::STATUS_PAUSED]);

        $this->artisan('listings:refresh');

        Queue::assertNothingPushed();
    }

    /** A dry run reports the drift and pushes nothing. */
    public function test_a_dry_run_pushes_nothing(): void
    {
        Queue::fake();

        $product = $this->product(cost: 30.00);
        $this->listing($product);

        $this->artisan('listings:refresh', ['--dry-run' => true]);

        Queue::assertNothingPushed();
    }

    // ------------------------------------------------------------- G2A

    /** A drifted G2A listing is re-pushed via its own job, same as G2G. */
    public function test_a_changed_price_queues_a_re_push_for_g2a(): void
    {
        Queue::fake();

        $product = $this->product(cost: 30.00);
        $this->listing($product, ['marketplace' => MarketplaceListing::MARKETPLACE_G2A]);

        $this->artisan('listings:refresh')->assertExitCode(0);

        Queue::assertPushed(SyncProductToG2AJob::class);
        Queue::assertNotPushed(SyncProductToG2GJob::class);
    }

    /** --marketplace=g2a must never touch a drifted G2G listing. */
    public function test_marketplace_scoping_leaves_the_other_marketplace_alone(): void
    {
        Queue::fake();

        $g2gProduct = $this->product(cost: 30.00);
        $this->listing($g2gProduct, ['marketplace' => MarketplaceListing::MARKETPLACE_G2G]);

        $g2aProduct = Product::create([
            'slug'                => 'amazon-50-eur-g2a',
            'name'                => 'Amazon 50 EUR G2A',
            'face_value_amount'   => 50.00,
            'face_value_currency' => 'EUR',
        ]);
        SupplierProductOffer::create([
            'product_id'      => $g2aProduct->id,
            'supplier_key'    => 'relograde',
            'supplier_sku'    => 'amazon-50-g2a',
            'cost_price'      => 30.00,
            'cost_price_usd'  => 30.00,
            'currency'        => 'EUR',
            'stock_available' => true,
        ]);
        $this->listing($g2aProduct, ['marketplace' => MarketplaceListing::MARKETPLACE_G2A]);

        $this->artisan('listings:refresh', ['--marketplace' => 'g2a'])->assertExitCode(0);

        Queue::assertPushed(SyncProductToG2AJob::class, 1);
        Queue::assertNotPushed(SyncProductToG2GJob::class);
    }

    /**
     * A large catalogue must not queue itself all at once.
     *
     * The cap is reported rather than silently applied: a run that quietly stopped
     * halfway would read as "everything is up to date".
     */
    public function test_the_run_is_capped_and_says_so(): void
    {
        Queue::fake();

        foreach (range(1, 3) as $i) {
            $product = Product::create(['slug' => 'p-'.$i, 'name' => 'Product '.$i]);

            SupplierProductOffer::create([
                'product_id'      => $product->id,
                'supplier_key'    => 'relograde',
                'supplier_sku'    => 'sku-'.$i,
                'cost_price'      => 30.00,
                'cost_price_usd'  => 30.00,
                'currency'        => 'EUR',
                'stock_available' => true,
            ]);

            $this->listing($product);
        }

        $this->artisan('listings:refresh', ['--limit' => 1])
            ->expectsOutputToContain('Capped at 1');

        Queue::assertPushed(SyncProductToG2GJob::class, 1);
    }
}
