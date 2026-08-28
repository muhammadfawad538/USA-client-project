<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\SupplierProductOffer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * What may and may not be deleted from the catalogue.
 *
 * The distinction that matters: a product with no offer at all is dead, but a
 * product whose offers are merely out of stock is alive and will come back. An
 * earlier version of this command treated the two the same and would have deleted
 * 802 real products, among them an Amazon 100 GBP card that Relograde was still
 * listing the same day.
 */
class PruneOrphanProductsTest extends TestCase
{
    use RefreshDatabase;

    private function product(string $name, string $key): Product
    {
        return Product::create(['unified_key' => $key, 'name' => $name, 'slug' => str($name)->slug()->toString()]);
    }

    private function offer(Product $product, bool $inStock, ?string $lastSeen = null): SupplierProductOffer
    {
        return SupplierProductOffer::create([
            'product_id'      => $product->id,
            'supplier_key'    => 'relograde',
            'supplier_sku'    => 'sku-'.$product->id,
            'cost_price'      => 10.0,
            'currency'        => 'EUR',
            'stock_available' => $inStock,
            'last_synced_at'  => $lastSeen ?? now(),
        ]);
    }

    /** A row nothing supplies can never be sold, so it goes. */
    public function test_a_product_with_no_offer_is_removed(): void
    {
        $this->product('Left behind', 'orphan|ANY|ANY|VAR|ANY');

        $this->artisan('catalog:prune-orphans')->assertSuccessful();

        $this->assertSame(0, Product::count());
    }

    /** Out of stock is not gone. This is the one that nearly went wrong. */
    public function test_a_product_that_is_merely_out_of_stock_is_kept(): void
    {
        $product = $this->product('Amazon 100 GBP', 'amazon|ANY|ANY|100.00|GBP');
        $this->offer($product, inStock: false, lastSeen: now()->toDateTimeString());

        $this->artisan('catalog:prune-orphans --stale')->assertSuccessful();

        $this->assertSame(1, Product::count(), 'The supplier still lists it, so it stays');
    }

    /** Something no supplier has listed for a month really has gone. */
    public function test_a_product_abandoned_by_its_supplier_is_removed(): void
    {
        $product = $this->product('Discontinued card', 'gone|ANY|ANY|10.00|EUR');
        $this->offer($product, inStock: false, lastSeen: now()->subDays(60)->toDateTimeString());

        $this->artisan('catalog:prune-orphans --stale')->assertSuccessful();

        $this->assertSame(0, Product::count());
    }

    /** Without --stale, an out of stock product is never touched. */
    public function test_the_plain_run_never_touches_a_product_with_offers(): void
    {
        $product = $this->product('Out of stock', 'oos|ANY|ANY|10.00|EUR');
        $this->offer($product, inStock: false, lastSeen: now()->subYear()->toDateTimeString());

        $this->artisan('catalog:prune-orphans')->assertSuccessful();

        $this->assertSame(1, Product::count());
    }

    /** Work somebody did by hand is never deleted, whatever its stock says. */
    public function test_a_hand_edited_product_is_always_kept(): void
    {
        $product = $this->product('Curated', 'curated|ANY|ANY|VAR|ANY');
        $product->forceFill(['is_edited' => true])->save();

        $this->artisan('catalog:prune-orphans --stale')->assertSuccessful();

        $this->assertSame(1, Product::count());
    }
}
