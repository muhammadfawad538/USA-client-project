<?php

namespace Tests\Feature;

use App\Models\G2AReservation;
use App\Models\MarketplaceOrder;
use App\Models\OrderDelivery;
use App\Models\Product;
use App\Services\Fulfilment\G2AReservationService;
use App\Services\Fulfilment\G2GDeliverySubmitter;
use App\Services\G2GService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * The same class of bug as the wrong-code/missing-serial fix for Relograde, found
 * by checking the lead's own request to do "the same check" for the other
 * suppliers: Zendit, Reloadly, and Relograde's own second (non-orderLines) code
 * path each record a PIN in delivery_meta -- their own extractDeliveries()
 * docblocks say outright that a PIN-voucher is useless without it -- but nothing
 * before this read delivery_meta back out again on the way to the buyer, on
 * either marketplace. The PIN was captured, then silently never delivered.
 */
class OrderDeliveryPinTest extends TestCase
{
    use RefreshDatabase;

    private function delivery(?string $pin, string $marketplace = 'g2g', string $orderReference = 'ORD-PIN-1'): OrderDelivery
    {
        return OrderDelivery::create([
            'marketplace'     => $marketplace,
            'order_reference' => $orderReference,
            'delivery_type'   => 'text_code',
            'delivery_value'  => 'CARD-NUMBER-1234',
            'delivery_meta'   => $pin === null ? null : ['pin' => $pin],
            'delivered_at'    => now(),
        ]);
    }

    // --------------------------------------------------------------- the model

    public function test_the_pin_is_appended_when_present(): void
    {
        $this->assertSame("CARD-NUMBER-1234\nPIN: 9876", $this->delivery('9876')->deliveredText());
    }

    public function test_nothing_is_appended_without_a_pin(): void
    {
        $this->assertSame('CARD-NUMBER-1234', $this->delivery(null)->deliveredText());
    }

    public function test_a_blank_pin_is_treated_the_same_as_no_pin(): void
    {
        $this->assertSame('CARD-NUMBER-1234', $this->delivery('')->deliveredText());
    }

    // ----------------------------------------------------------------- to G2G

    public function test_g2g_delivery_includes_the_pin_in_the_code_sent(): void
    {
        $product = Product::create(['slug' => 'pin-test-product', 'name' => 'Pin Test Product']);

        $order = MarketplaceOrder::create([
            'marketplace'   => 'g2g',
            'order_id'      => 'ORD-PIN-G2G',
            'order_status'  => 'paid',
            'purchased_qty' => 1,
            'product_id'    => 'g2g-product-pin',
        ]);

        $order->forceFill(['fulfillment_status' => 'purchased'])->save();

        $this->delivery('4321', 'g2g', 'ORD-PIN-G2G');

        $sentContent = null;

        $this->mock(G2GService::class, function (MockInterface $m) use (&$sentContent) {
            $m->shouldReceive('deliverOrderCodes')
                ->once()
                ->withArgs(function (string $orderId, string $deliveryId, array $codes) use (&$sentContent) {
                    $sentContent = $codes[0]['content'] ?? null;

                    return true;
                })
                ->andReturn(['status' => 'ok']);
        });

        app(G2GDeliverySubmitter::class)->submit($order->fresh(), 'DLV-PIN-1');

        $this->assertSame("CARD-NUMBER-1234\nPIN: 4321", $sentContent);
    }

    // ----------------------------------------------------------------- to G2A

    public function test_g2a_inventory_includes_the_pin_in_the_value_sent(): void
    {
        $order = MarketplaceOrder::create([
            'marketplace'   => 'g2a',
            'order_id'      => 'G2A-PIN-1',
            'purchased_qty' => 1,
        ]);

        $order->forceFill(['fulfillment_status' => 'purchased'])->save();

        $product = Product::create(['slug' => 'g2a-pin-product', 'name' => 'G2A Pin Product']);

        \App\Models\MarketplaceListing::create([
            'product_id'     => $product->id,
            'marketplace'    => 'g2a',
            'is_enabled'     => true,
            'listed_price'   => 9.99,
            'listed_currency' => 'EUR',
        ]);

        G2AReservation::create([
            'reservation_id' => 'RES-G2A-PIN-1', 'status' => 'confirmed',
            'items' => [['g2a_product_id' => 'g2a-prod-1', 'product_id' => $product->id, 'quantity' => 1]],
            'expires_at' => now()->addHour(), 'g2a_order_id' => 'G2A-PIN-1',
        ]);

        $this->delivery('5555', 'g2a', 'G2A-PIN-1');

        $result = app(G2AReservationService::class)->inventory('G2A-PIN-1');

        $this->assertSame('ready', $result['status']);
        $this->assertSame("CARD-NUMBER-1234\nPIN: 5555", $result['stock'][0]['inventory'][0]['value']);
    }

    // -------------------------------------------------- manual push unaffected

    /** An operator-typed code has no pin in meta, so manual push is unchanged. */
    public function test_manual_fulfilment_push_is_unaffected_by_the_pin_change(): void
    {
        $order = MarketplaceOrder::create([
            'marketplace'   => 'g2g',
            'order_id'      => 'ORD-PIN-MANUAL',
            'order_status'  => 'to_deliver',
            'purchased_qty' => 1,
        ]);
        $order->forceFill(['g2g_delivery_id' => 'DLV-MANUAL-1', 'fulfillment_status' => 'held'])->save();

        $sentContent = null;

        $this->mock(G2GService::class, function (MockInterface $m) use (&$sentContent) {
            $m->shouldReceive('orderDetails')->andReturn(['payload' => ['order_status' => 'to_deliver']]);
            $m->shouldReceive('deliverOrderCodes')
                ->once()
                ->withArgs(function (string $orderId, string $deliveryId, array $codes) use (&$sentContent) {
                    $sentContent = $codes[0]['content'] ?? null;

                    return true;
                })
                ->andReturn([]);
        });

        app(\App\Services\Fulfilment\ManualFulfilment::class)->push($order->fresh(), ['TYPED-CODE-1'], 'admin');

        $this->assertSame('TYPED-CODE-1', $sentContent);
    }
}
