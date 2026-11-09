<?php

namespace Tests\Feature;

use App\Models\MarketplaceOrder;
use App\Models\Product;
use App\Models\SupplierProductOffer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DiagnoseOrderCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_non_eur_relograde_offer_is_now_used_and_webhooks_are_listed(): void
    {
        $product = Product::create(['slug' => 'ml-4770', 'name' => 'Mobile Legends 4770 Diamonds']);

        SupplierProductOffer::create([
            'product_id' => $product->id, 'supplier_key' => 'relograde', 'supplier_sku' => 'ml-4770',
            'cost_price' => 55.00, 'cost_price_usd' => 55.00, 'currency' => 'USD', 'stock_available' => true,
        ]);

        DB::table('g2g_product_mappings')->insert([
            'product_id' => $product->id, 'g2g_product_id' => 'P1', 'g2g_offer_id' => 'O1',
            'supplier_cost' => 5, 'created_at' => now(), 'updated_at' => now(),
        ]);

        MarketplaceOrder::create([
            'marketplace' => 'g2g', 'order_id' => 'ORD-D1', 'product_id' => 'P1', 'offer_id' => 'O1',
            'purchased_qty' => 1, 'unit_price' => 11.14, 'currency' => 'USD',
        ]);

        \App\Models\WebhookEvent::create([
            'marketplace' => 'g2g', 'event_id' => 'E1', 'event_type' => 'order.confirmed',
            'order_id' => 'ORD-D1', 'status' => 'processed', 'payload' => [],
        ]);
        \App\Models\WebhookEvent::create([
            'marketplace' => 'g2g', 'event_id' => 'E2', 'event_type' => 'order.api_delivery',
            'order_id' => 'ORD-D1', 'status' => 'processed',
            'payload' => ['event_type' => 'order.api_delivery', 'payload' => ['order_id' => 'ORD-D1', 'delivery_id' => 'SECRET-DLV-1']],
        ]);
        \App\Models\WebhookEvent::create([
            'marketplace' => 'g2g', 'event_id' => 'E3', 'event_type' => 'order.api_delivery',
            'order_id' => 'ORD-D1', 'status' => 'processed',
            'payload' => ['event_type' => 'order.api_delivery', 'payload' => ['order_id' => 'ORD-D1', 'delivery_summary' => ['delivery_id' => 'SECRET-DLV-2', 'delivery_mode' => 'api']]],
        ]);

        $this->artisan('orders:diagnose', ['order_id' => 'ORD-D1'])
            ->expectsOutputToContain('Mobile Legends 4770 Diamonds')
            ->expectsOutputToContain('order.confirmed')
            ->expectsOutputToContain('order_id, delivery_id')   // field names are listed...
            ->expectsOutputToContain('delivery_summary{delivery_id, delivery_mode}')   // nested names too
            ->doesntExpectOutputToContain('SECRET-DLV-1')       // ...but never their values
            ->doesntExpectOutputToContain('SECRET-DLV-2')
            ->assertSuccessful();

        // The USD Relograde offer is routable now that every Relograde purchase is paid in EUR.
        $this->assertCount(1, app(\App\Services\Suppliers\SupplierRoutingEngine::class)->rankedOffers($product->id));

        // Read-only: nothing about the order changed.
        $this->assertNull(MarketplaceOrder::reference('g2g', 'ORD-D1')->first()->fulfillment_status);
    }

    public function test_unknown_order_fails_cleanly(): void
    {
        $this->artisan('orders:diagnose', ['order_id' => 'NOPE'])->assertFailed();
    }
}
