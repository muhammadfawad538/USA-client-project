<?php

namespace Tests\Feature;

use App\Models\MarketplaceListing;
use App\Models\MarketplaceOrder;
use App\Models\Product;
use App\Models\SupplierProductOffer;
use App\Services\Fulfilment\OrderFulfilment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakesSuppliers;
use Tests\TestCase;

/**
 * PurchasePreflight's G2A resolution path (resolveG2AMapping()).
 *
 * The G2A analogue of PurchaseSafeguardTest's own G2G mapping coverage: G2A
 * has no mapping table of its own, so this resolves against
 * MarketplaceListing.external_offer_id/external_product_id instead of
 * g2g_product_mappings -- but the same rule holds, for the same reason: an
 * offer id names one listing precisely, a product id alone can cover more
 * than one, and an order that does not say which offer was bought must be
 * held rather than guessed at.
 */
class G2APurchaseMappingTest extends TestCase
{
    use FakesSuppliers;
    use RefreshDatabase;

    private function listing(array $attributes): Product
    {
        $product = Product::create([
            'slug'                => $attributes['slug'],
            'name'                => $attributes['name'],
            'price_incl_vat'      => $attributes['cost'],
            'price_currency'      => 'eur',
            'face_value_amount'   => $attributes['face_value'],
            'face_value_currency' => 'EUR',
        ]);

        SupplierProductOffer::create([
            'product_id'      => $product->id,
            'supplier_key'    => 'relograde',
            'supplier_sku'    => $attributes['slug'],
            'cost_price'      => $attributes['cost'],
            'cost_price_usd'  => $attributes['cost'],
            'currency'        => 'EUR',
            'stock_available' => true,
        ]);

        MarketplaceListing::create([
            'product_id'           => $product->id,
            'marketplace'          => MarketplaceListing::MARKETPLACE_G2A,
            'is_enabled'           => true,
            'status'               => MarketplaceListing::STATUS_LISTED,
            'external_offer_id'    => $attributes['offer_id'],
            'external_product_id'  => $attributes['product_id'] ?? 'g2a-amazon-brand',
        ]);

        return $product;
    }

    private function fulfil(array $overrides = [])
    {
        $orderData = array_merge([
            'order_id'          => 'G2A-ORDER-1',
            'order_status'      => 'delivery',
            'amount'            => 60.00,
            'unit_price'        => 60.00,
            'purchased_qty'     => 1,
            'product_id'        => 'g2a-amazon-brand',
            'offer_id'          => 'offer-50',
            'checkout_currency' => 'EUR',
        ], $overrides);

        // OrderFulfilment::fulfil() claims the purchase via a conditional UPDATE,
        // not an upsert -- in production the order row is already there by this
        // point (ProcessG2AOrdersSync's own updateOrCreate runs before it ever
        // dispatches FulfilG2AOrderJob), so the same has to happen here.
        MarketplaceOrder::updateOrCreate(
            ['marketplace' => MarketplaceOrder::MARKETPLACE_G2A, 'order_id' => $orderData['order_id']],
            $orderData
        );

        return app(OrderFulfilment::class)->fulfil(MarketplaceOrder::MARKETPLACE_G2A, $orderData);
    }

    public function test_the_offer_id_decides_which_denomination_is_bought(): void
    {
        $this->listing(['slug' => 'g2a-amazon-5', 'name' => 'Amazon 5 EUR', 'face_value' => 5.00, 'cost' => 4.50, 'offer_id' => 'offer-5']);
        $this->listing(['slug' => 'g2a-amazon-50', 'name' => 'Amazon 50 EUR', 'face_value' => 50.00, 'cost' => 45.00, 'offer_id' => 'offer-50']);
        $supplier = $this->fakeSupplier('relograde');

        $outcome = $this->fulfil(['offer_id' => 'offer-50']);

        $this->assertTrue($outcome->purchasedSuccessfully());
        $this->assertSame(1, $supplier->orderCalls);
        $this->assertSame('g2a-amazon-50', $supplier->orders[0]['sku']);
    }

    public function test_an_ambiguous_product_id_without_an_offer_id_is_held_rather_than_guessed(): void
    {
        $this->listing(['slug' => 'g2a-amazon-5', 'name' => 'Amazon 5 EUR', 'face_value' => 5.00, 'cost' => 4.50, 'offer_id' => 'offer-5']);
        $this->listing(['slug' => 'g2a-amazon-50', 'name' => 'Amazon 50 EUR', 'face_value' => 50.00, 'cost' => 45.00, 'offer_id' => 'offer-50']);
        $supplier = $this->fakeSupplier('relograde');

        $outcome = $this->fulfil(['offer_id' => null]);

        $this->assertSame('held', $outcome->state);
        $this->assertSame(0, $supplier->orderCalls);
        $this->assertStringContainsString('did not say which offer', $outcome->message);
    }

    public function test_an_unmapped_g2a_item_is_held(): void
    {
        $supplier = $this->fakeSupplier('relograde');

        $outcome = $this->fulfil();

        $this->assertSame('held', $outcome->state);
        $this->assertSame(0, $supplier->orderCalls);
        $this->assertStringContainsString('No product of ours is mapped to G2A item', $outcome->message);
    }

    public function test_a_g2g_mapping_with_the_same_offer_id_does_not_leak_into_a_g2a_order(): void
    {
        // The exact same offer id string, mapped on G2G only -- a G2A order quoting
        // it must still resolve against MarketplaceListing, not g2g_product_mappings.
        $product = Product::create(['slug' => 'g2g-only', 'name' => 'G2G Only Product']);

        \DB::table('g2g_product_mappings')->insert([
            'product_id'     => $product->id,
            'g2g_product_id' => 'shared-brand',
            'g2g_offer_id'   => 'offer-50',
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        $supplier = $this->fakeSupplier('relograde');

        $outcome = $this->fulfil(['offer_id' => 'offer-50', 'product_id' => 'shared-brand']);

        $this->assertSame('held', $outcome->state);
        $this->assertSame(0, $supplier->orderCalls);
    }

    /** A single listing is still unambiguous without an offer id, same as G2G's own rule. */
    public function test_a_single_listing_still_resolves_without_an_offer_id(): void
    {
        $this->listing(['slug' => 'g2a-amazon-50', 'name' => 'Amazon 50 EUR', 'face_value' => 50.00, 'cost' => 45.00, 'offer_id' => 'offer-50']);
        $supplier = $this->fakeSupplier('relograde');

        $outcome = $this->fulfil(['offer_id' => null]);

        $this->assertTrue($outcome->purchasedSuccessfully());
        $this->assertSame(1, $supplier->orderCalls);
    }
}
