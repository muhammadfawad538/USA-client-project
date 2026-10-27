<?php

namespace Tests\Feature;

use App\Models\MarketplaceOrder;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The client's own ask: confirming the right thing was bought, from the
 * right purchase, used to mean cross-referencing the Orders screen and
 * Supplier Purchases by hand -- no product shown on either, no link between
 * them, and no supplier label at all on Supplier Purchases.
 */
class SupplierPurchaseOrderLinkTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    public function test_the_marketplace_order_links_to_its_relograde_purchase(): void
    {
        $marketplaceOrder = MarketplaceOrder::create([
            'marketplace'          => MarketplaceOrder::MARKETPLACE_G2G,
            'order_id'             => 'ORDER-LINK-1',
            'order_status'         => 'paid',
            'amount'               => 45.00,
            'unit_price'           => 45.00,
            'purchased_qty'        => 1,
            'currency'             => 'EUR',
            'checkout_currency'    => 'EUR',
            'product_id'           => 'g2g-product-abc',
        ]);
        $marketplaceOrder->forceFill([
            'fulfillment_status'    => 'purchased',
            'fulfillment_supplier'  => 'relograde',
            'fulfillment_reference' => 'RELO-LINK-1',
            'payment_confirmed_at'  => now(),
        ])->save();

        $purchase = Order::create([
            'trx'            => 'RELO-LINK-1',
            'type'           => 'api',
            'state'          => 'production',
            'payment_status' => 'paid',
            'order_status'   => 'finished',
            'price_currency' => 'eur',
            'price_amount'   => 45.00,
        ]);

        $response = $this->actingAs($this->admin())
            ->getJson(route('admin.g2g.orders.data').'?draw=1&start=0&length=10')
            ->assertOk();

        $fulfillmentCell = $response->json('data.0.fulfillment');

        $this->assertStringContainsString('View supplier purchase', $fulfillmentCell);
        $this->assertStringContainsString(route('admin.orders.view', $purchase->id), $fulfillmentCell);
    }

    public function test_the_supplier_purchase_shows_its_product_and_links_back_to_the_order(): void
    {
        $marketplaceOrder = MarketplaceOrder::create([
            'marketplace'       => MarketplaceOrder::MARKETPLACE_G2G,
            'order_id'          => 'ORDER-LINK-2',
            'order_status'      => 'paid',
            'amount'            => 45.00,
            'unit_price'        => 45.00,
            'purchased_qty'     => 1,
            'currency'          => 'EUR',
            'checkout_currency' => 'EUR',
            'product_id'        => 'g2g-product-abc',
        ]);
        $marketplaceOrder->forceFill([
            'fulfillment_status'    => 'purchased',
            'fulfillment_supplier'  => 'relograde',
            'fulfillment_reference' => 'RELO-LINK-2',
            'payment_confirmed_at'  => now(),
        ])->save();

        $purchase = Order::create([
            'trx'            => 'RELO-LINK-2',
            'type'           => 'api',
            'state'          => 'production',
            'payment_status' => 'paid',
            'order_status'   => 'finished',
            'price_currency' => 'eur',
            'price_amount'   => 45.00,
        ]);

        OrderItem::create([
            'order_id'     => $purchase->id,
            'product_slug' => 'amazon-50-eur',
            'product_name' => 'Amazon 50 EUR',
        ]);

        $response = $this->actingAs($this->admin())
            ->getJson(route('admin.orders.data').'?draw=1&start=0&length=10')
            ->assertOk();

        $this->assertStringContainsString('Relograde', $response->json('data.0.supplier'));
        $this->assertStringContainsString('Amazon 50 EUR', $response->json('data.0.product'));
        $this->assertStringContainsString('ORDER-LINK-2', $response->json('data.0.fulfils_order'));
        $this->assertStringContainsString(route('admin.g2g.orders.view', $marketplaceOrder->id), $response->json('data.0.fulfils_order'));
    }

    public function test_the_marketplace_orders_screen_shows_the_product_name(): void
    {
        $product = Product::create([
            'slug'                => 'amazon-50-eur',
            'name'                => 'Amazon 50 EUR',
            'face_value_amount'   => 50.00,
            'face_value_currency' => 'EUR',
        ]);

        DB::table('g2g_product_mappings')->insert([
            'product_id'     => $product->id,
            'g2g_product_id' => 'g2g-product-abc',
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        MarketplaceOrder::create([
            'marketplace'       => MarketplaceOrder::MARKETPLACE_G2G,
            'order_id'          => 'ORDER-LINK-3',
            'order_status'      => 'paid',
            'amount'            => 45.00,
            'unit_price'        => 45.00,
            'purchased_qty'     => 1,
            'currency'          => 'EUR',
            'checkout_currency' => 'EUR',
            'product_id'        => 'g2g-product-abc',
        ]);

        $response = $this->actingAs($this->admin())
            ->getJson(route('admin.g2g.orders.data').'?draw=1&start=0&length=10')
            ->assertOk();

        $this->assertStringContainsString('Amazon 50 EUR', $response->json('data.0.product'));
    }

    public function test_no_link_shown_when_nothing_matches(): void
    {
        Order::create([
            'trx'            => 'RELO-ORPHAN',
            'type'           => 'api',
            'state'          => 'production',
            'payment_status' => 'paid',
            'order_status'   => 'finished',
            'price_currency' => 'eur',
            'price_amount'   => 10.00,
        ]);

        $response = $this->actingAs($this->admin())
            ->getJson(route('admin.orders.data').'?draw=1&start=0&length=10')
            ->assertOk();

        $this->assertStringNotContainsString('<a href', $response->json('data.0.fulfils_order'));
    }
}
