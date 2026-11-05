<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\SupplierProductOffer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MarketplaceListingsSupplierFilterTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function product(string $name): Product
    {
        $n = Product::count() + 1;
        return Product::create(['slug' => 'product-'.$n, 'name' => $name]);
    }

    private function offer(Product $product, string $supplierKey): SupplierProductOffer
    {
        return SupplierProductOffer::create([
            'product_id'   => $product->id,
            'supplier_key' => $supplierKey,
            'supplier_sku' => 'SKU-' . $product->id . '-' . $supplierKey,
            'cost_price'   => 10.00,
            'currency'     => 'USD',
        ]);
    }

        private function visit(array $query = [])
{
    return $this->actingAs($this->admin())
        ->get(route('admin.marketplace.listings.index', $query));
}

    public function test_product_with_multiple_supplier_offers_appears_under_both_filters_and_shows_both_keys()
    {
        $product = $this->product('Multi-Supply Product');
        $this->offer($product, 'keybin');
        $this->offer($product, 'zendit');

        // Verify the product exists with offers from both suppliers
        $this->assertCount(2, $product->liveOffers()->get());
        $this->assertContains('keybin', $product->supplierOffers()->pluck('supplier_key')->all());
        $this->assertContains('zendit', $product->supplierOffers()->pluck('supplier_key')->all());

        // Visit the index page without any supplier filter
        $response = $this->visit(['supplier' => '']);
        $response->assertStatus(200);
        $this->assertStringContainsString('Multi-Supply Product', $response->getContent());

        // Check that the supplier column contains badges for both suppliers
        $this->assertStringContainsString('keybin', $response->getContent());
        $this->assertStringContainsString('zendit', $response->getContent());

        // Filter by keybin: product still appears (it has a keybin offer), and the
        // Supplier(s) column shows all its keys with the filtered one first.
        $response = $this->visit(['supplier' => 'keybin']);
        $response->assertStatus(200);
        $this->assertStringContainsString('Keybin', $response->getContent());
        $this->assertStringContainsString('Zendit', $response->getContent());
        $this->assertStringContainsString('Multi-Supply Product', $response->getContent());

        // Filter by zendit: product still appears, zendit badge first.
        $response = $this->visit(['supplier' => 'zendit']);
        $response->assertStatus(200);
        $this->assertStringContainsString('Zendit', $response->getContent());
        $this->assertStringContainsString('Keybin', $response->getContent());
        $this->assertStringContainsString('Multi-Supply Product', $response->getContent());
    }

    public function test_product_with_single_supplier_shows_one_key(): void
    {
        $product = $this->product('Single Supplied Product');
        $this->offer($product, 'keybin');

        // Verify the product exists with offer from one supplier
        $this->assertCount(1, $product->liveOffers()->get());
        $this->assertContains('keybin', $product->supplierOffers()->pluck('supplier_key')->all());

        $response = $this->visit(['supplier' => '']);
        $response->assertStatus(200);
        $this->assertStringContainsString('Single Supplied Product', $response->getContent());
        $this->assertStringContainsString('keybin', $response->getContent());
        $this->assertStringNotContainsString('zendit', $response->getContent());

        $response = $this->visit(['supplier' => 'keybin']);
        $response->assertStatus(200);
        $this->assertStringContainsString('keybin', $response->getContent());
        $this->assertStringNotContainsString('zendit', $response->getContent());
    }

    public function test_product_with_no_offers_shows_empty_supplier_cell(): void
    {
        $product = $this->product('No Offers Product');

        // Verify the product has no offers
        $this->assertCount(0, $product->liveOffers()->get());

        $response = $this->visit(['supplier' => '']);
        $response->assertStatus(200);

        // The supplier cell should be empty (no supplier badges)
        // Check specifically that there are no supplier-key badges in the table row
        // "badge bg-light text-dark border" is our supplier badge class
        $this->assertStringNotContainsString('badge bg-light text-dark border', $response->getContent());
        $this->assertStringContainsString('No Offers Product', $response->getContent());
    }

    public function test_filter_excludes_products_with_no_offer_from_chosen_supplier(): void
    {
        $withOffers = $this->product('Has Offer Product');
        $withoutOffers = $this->product('No Offer Product');
        $this->offer($withOffers, 'keybin');

        // Filter by keybin: product with offers shows
        $response = $this->visit(['supplier' => 'keybin'])->assertOk();
        $this->assertStringContainsString('Has Offer Product', $response->getContent());

        // Product without offers does NOT show under a specific supplier filter
        // (the filter applies to supplierOffers relation, which is empty for this product)
        $this->assertStringNotContainsString('No Offer Product', $response->getContent());
    }
}