<?php

namespace Tests\Feature;

use App\Models\G2AReservation;
use App\Models\MarketplaceListing;
use App\Models\MarketplaceOrder;
use App\Models\Product;
use App\Models\SupplierProductOffer;
use App\Services\Suppliers\Data\SupplierOrderResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakesSuppliers;
use Tests\TestCase;

/**
 * G2A's confirmed Merchant API contract -- G2A calls these five routes on
 * DigVault, not the other way around. Confirmed directly by the client and
 * by the official "User guide to G2A API" PDF's own "Dropshipping flow"
 * diagram, after an earlier, incorrect outbound implementation was caught
 * and removed.
 *
 *   POST   /g2a/reservation                     array of {product_id, quantity, additional_data}
 *   PUT    /g2a/reservation/{reservation_id}     renew
 *   DELETE /g2a/reservation/{reservation_id}     release
 *   POST   /g2a/order                            {reservation_id, g2a_order_id}
 *   GET    /g2a/order/{order_id}/inventory       poll until ready
 *
 * Every test here goes through the real HTTP routes with the real auth
 * middleware, the same way G2GOrderDeliveryTest exercises G2G's webhook
 * route rather than calling the service class directly -- this is the
 * actual contract surface G2A talks to.
 */
class G2AMerchantApiTest extends TestCase
{
    use FakesSuppliers;
    use RefreshDatabase;

    private const TOKEN = 'test-merchant-token';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.g2a.merchant_inbound_token' => self::TOKEN]);
    }

    private function asG2A(): \Illuminate\Testing\TestResponse|static
    {
        return $this->withHeader('Authorization', 'Bearer '.self::TOKEN);
    }

    /** A product mapped to a G2A item, with live supplier stock. */
    private function mappedProduct(string $g2aProductId, float $cost = 45.00, bool $inStock = true): Product
    {
        $product = Product::create([
            'slug'                => 'g2a-mapped-'.$g2aProductId,
            'name'                => 'Mapped Product '.$g2aProductId,
            'face_value_amount'   => 50.00,
            'face_value_currency' => 'EUR',
        ]);

        SupplierProductOffer::create([
            'product_id'      => $product->id,
            'supplier_key'    => 'relograde',
            'supplier_sku'    => 'sku-'.$g2aProductId,
            'cost_price'      => $cost,
            'cost_price_usd'  => $cost,
            'currency'        => 'EUR',
            'stock_available' => $inStock,
        ]);

        MarketplaceListing::create([
            'product_id'          => $product->id,
            'marketplace'         => MarketplaceListing::MARKETPLACE_G2A,
            'is_enabled'          => true,
            'status'              => MarketplaceListing::STATUS_LISTED,
            'external_offer_id'   => 'offer-'.$g2aProductId,
            'external_product_id' => $g2aProductId,
            'listed_price'        => $cost + 10,
            'listed_currency'     => 'EUR',
        ]);

        return $product;
    }

    private function reserve(array $items)
    {
        return $this->asG2A()->postJson('/api/g2a/reservation', $items);
    }

    // ----------------------------------------------------------------- auth

    public function test_an_unauthenticated_reservation_request_is_refused(): void
    {
        $this->postJson('/api/g2a/reservation', [['product_id' => '1', 'quantity' => 1]])
            ->assertStatus(401);
    }

    public function test_a_wrong_token_is_refused(): void
    {
        $this->withHeader('Authorization', 'Bearer wrong-token')
            ->postJson('/api/g2a/reservation', [['product_id' => '1', 'quantity' => 1]])
            ->assertStatus(401);
    }

    public function test_an_unconfigured_merchant_api_refuses_everything(): void
    {
        config(['services.g2a.merchant_inbound_token' => null]);

        $this->asG2A()->postJson('/api/g2a/reservation', [['product_id' => '1', 'quantity' => 1]])
            ->assertStatus(503);
    }

    // ----------------------------------------------------------- reservation

    public function test_a_mapped_in_stock_item_is_reserved(): void
    {
        $this->mappedProduct('1000001');

        $response = $this->reserve([['product_id' => '1000001', 'quantity' => 2]])->assertOk();

        $this->assertNotEmpty($response->json('reservation_id'));
        $this->assertSame([['product_id' => '1000001', 'quantity' => 2]], $response->json('stock'));

        $reservation = G2AReservation::where('reservation_id', $response->json('reservation_id'))->first();
        $this->assertNotNull($reservation);
        $this->assertSame(G2AReservation::STATUS_RESERVED, $reservation->status);
    }

    /** Confirmed: "Time to keep reservation active: 30 minutes" (User Guide, p.19). */
    public function test_a_reservation_expires_in_30_minutes(): void
    {
        $this->mappedProduct('1000001');
        $response = $this->reserve([['product_id' => '1000001', 'quantity' => 1]])->assertOk();

        $reservation = G2AReservation::where('reservation_id', $response->json('reservation_id'))->first();

        $this->assertTrue($reservation->expires_at->between(now()->addMinutes(29), now()->addMinutes(31)));
    }

    public function test_an_unmapped_product_is_refused_with_400(): void
    {
        $this->reserve([['product_id' => 'no-such-product', 'quantity' => 1]])
            ->assertStatus(400);

        $this->assertSame(0, G2AReservation::count());
    }

    public function test_a_product_with_no_supplier_stock_is_refused(): void
    {
        $this->mappedProduct('1000002', inStock: false);

        $this->reserve([['product_id' => '1000002', 'quantity' => 1]])->assertStatus(400);
    }

    /** All-or-nothing: one bad item in a multi-item request refuses the whole reservation. */
    public function test_one_unmapped_item_refuses_the_whole_multi_item_reservation(): void
    {
        $this->mappedProduct('1000001');

        $this->reserve([
            ['product_id' => '1000001', 'quantity' => 1],
            ['product_id' => 'missing', 'quantity' => 1],
        ])->assertStatus(400);

        $this->assertSame(0, G2AReservation::count());
    }

    public function test_a_multi_item_reservation_is_granted_when_every_item_is_available(): void
    {
        $this->mappedProduct('1000001');
        $this->mappedProduct('1000002');

        $response = $this->reserve([
            ['product_id' => '1000001', 'quantity' => 1],
            ['product_id' => '1000002', 'quantity' => 3],
        ])->assertOk();

        $this->assertCount(2, $response->json('stock'));
    }

    public function test_an_empty_array_is_refused(): void
    {
        $this->reserve([])->assertStatus(400);
    }

    public function test_a_non_array_body_is_refused(): void
    {
        $this->asG2A()->postJson('/api/g2a/reservation', ['product_id' => '1', 'quantity' => 1])
            ->assertStatus(400);
    }

    public function test_additional_data_is_stored_without_being_examined(): void
    {
        $this->mappedProduct('1000001');

        $response = $this->reserve([
            ['product_id' => '1000001', 'quantity' => 1, 'additional_data' => ['note' => 'gift wrap']],
        ])->assertOk();

        $reservation = G2AReservation::where('reservation_id', $response->json('reservation_id'))->first();
        $this->assertSame(['note' => 'gift wrap'], $reservation->items[0]['additional_data']);
    }

    // -------------------------------------------------------------- renewal

    public function test_renewing_a_reservation_extends_its_expiry(): void
    {
        $this->mappedProduct('1000001');
        $reservationId = $this->reserve([['product_id' => '1000001', 'quantity' => 1]])->json('reservation_id');

        $reservation = G2AReservation::where('reservation_id', $reservationId)->first();
        $reservation->update(['expires_at' => now()->addMinutes(2)]);

        $this->asG2A()->putJson("/api/g2a/reservation/{$reservationId}")->assertOk();

        $this->assertTrue($reservation->fresh()->expires_at->isAfter(now()->addMinutes(25)));
    }

    public function test_renewing_an_unknown_reservation_is_404(): void
    {
        $this->asG2A()->putJson('/api/g2a/reservation/no-such-id')->assertStatus(404);
    }

    public function test_renewing_an_already_confirmed_reservation_is_409(): void
    {
        $this->mappedProduct('1000001');
        $reservationId = $this->reserve([['product_id' => '1000001', 'quantity' => 1]])->json('reservation_id');

        $this->fakeSupplier('relograde');
        $this->asG2A()->postJson('/api/g2a/order', ['reservation_id' => $reservationId, 'g2a_order_id' => 'ORD-1']);

        $this->asG2A()->putJson("/api/g2a/reservation/{$reservationId}")->assertStatus(409);
    }

    // -------------------------------------------------------------- release

    public function test_releasing_a_reservation_marks_it_released(): void
    {
        $this->mappedProduct('1000001');
        $reservationId = $this->reserve([['product_id' => '1000001', 'quantity' => 1]])->json('reservation_id');

        $this->asG2A()->deleteJson("/api/g2a/reservation/{$reservationId}")->assertOk();

        $this->assertSame(G2AReservation::STATUS_RELEASED, G2AReservation::where('reservation_id', $reservationId)->first()->status);
    }

    /** Releasing twice is not an error -- idempotent. */
    public function test_releasing_a_reservation_twice_is_still_ok(): void
    {
        $this->mappedProduct('1000001');
        $reservationId = $this->reserve([['product_id' => '1000001', 'quantity' => 1]])->json('reservation_id');

        $this->asG2A()->deleteJson("/api/g2a/reservation/{$reservationId}")->assertOk();
        $this->asG2A()->deleteJson("/api/g2a/reservation/{$reservationId}")->assertOk();
    }

    public function test_releasing_an_unknown_reservation_is_404(): void
    {
        $this->asG2A()->deleteJson('/api/g2a/reservation/no-such-id')->assertStatus(404);
    }

    public function test_releasing_a_confirmed_reservation_is_409(): void
    {
        $this->mappedProduct('1000001');
        $reservationId = $this->reserve([['product_id' => '1000001', 'quantity' => 1]])->json('reservation_id');
        $this->fakeSupplier('relograde');
        $this->asG2A()->postJson('/api/g2a/order', ['reservation_id' => $reservationId, 'g2a_order_id' => 'ORD-1']);

        $this->asG2A()->deleteJson("/api/g2a/reservation/{$reservationId}")->assertStatus(409);
    }

    // ---------------------------------------------------------------- order

    public function test_confirming_an_order_buys_from_the_supplier_and_returns_the_key(): void
    {
        $this->mappedProduct('1000001');
        $supplier = $this->fakeSupplier('relograde');
        $reservationId = $this->reserve([['product_id' => '1000001', 'quantity' => 1]])->json('reservation_id');

        $response = $this->asG2A()
            ->postJson('/api/g2a/order', ['reservation_id' => $reservationId, 'g2a_order_id' => 'ORD-READY-1'])
            ->assertOk();

        $this->assertSame(1, $supplier->orderCalls);

        $stock = $response->json('stock');
        $this->assertCount(1, $stock);
        $this->assertSame('1000001', $stock[0]['product_id']);
        $this->assertCount(1, $stock[0]['inventory']);
        $this->assertArrayHasKey('id', $stock[0]['inventory'][0]);
        $this->assertArrayHasKey('value', $stock[0]['inventory'][0]);
        $this->assertArrayHasKey('kind', $stock[0]['inventory'][0]);
        $this->assertSame('CODE-1', $stock[0]['inventory'][0]['value']);
    }

    public function test_confirming_an_order_creates_the_marketplace_order_row(): void
    {
        $this->mappedProduct('1000001');
        $this->fakeSupplier('relograde');
        $reservationId = $this->reserve([['product_id' => '1000001', 'quantity' => 1]])->json('reservation_id');

        $this->asG2A()->postJson('/api/g2a/order', ['reservation_id' => $reservationId, 'g2a_order_id' => 'ORD-ROW-1']);

        $order = MarketplaceOrder::reference(MarketplaceOrder::MARKETPLACE_G2A, 'ORD-ROW-1')->first();
        $this->assertNotNull($order);
        $this->assertSame('purchased', $order->fulfillment_status);
    }

    /** The documented 202 "Order created without stock" -- a supplier that cannot fulfil yet. */
    public function test_an_order_the_supplier_cannot_fulfil_yet_returns_202(): void
    {
        $this->mappedProduct('1000001');
        $this->fakeRefusingSupplier('relograde', 'temporarily out of stock');
        $reservationId = $this->reserve([['product_id' => '1000001', 'quantity' => 1]])->json('reservation_id');

        $this->asG2A()
            ->postJson('/api/g2a/order', ['reservation_id' => $reservationId, 'g2a_order_id' => 'ORD-PENDING-1'])
            ->assertStatus(202);
    }

    public function test_confirming_an_unknown_reservation_is_404(): void
    {
        $this->asG2A()->postJson('/api/g2a/order', ['reservation_id' => 'no-such-id', 'g2a_order_id' => 'ORD-X'])
            ->assertStatus(404);
    }

    public function test_confirming_an_expired_reservation_is_410(): void
    {
        $this->mappedProduct('1000001');
        $reservationId = $this->reserve([['product_id' => '1000001', 'quantity' => 1]])->json('reservation_id');
        G2AReservation::where('reservation_id', $reservationId)->update(['expires_at' => now()->subMinute()]);

        $this->asG2A()->postJson('/api/g2a/order', ['reservation_id' => $reservationId, 'g2a_order_id' => 'ORD-X'])
            ->assertStatus(410);
    }

    public function test_confirming_a_released_reservation_is_409(): void
    {
        $this->mappedProduct('1000001');
        $reservationId = $this->reserve([['product_id' => '1000001', 'quantity' => 1]])->json('reservation_id');
        $this->asG2A()->deleteJson("/api/g2a/reservation/{$reservationId}");

        $this->asG2A()->postJson('/api/g2a/order', ['reservation_id' => $reservationId, 'g2a_order_id' => 'ORD-X'])
            ->assertStatus(409);
    }

    public function test_missing_fields_are_refused(): void
    {
        $this->asG2A()->postJson('/api/g2a/order', ['reservation_id' => 'x'])->assertStatus(400);
        $this->asG2A()->postJson('/api/g2a/order', ['g2a_order_id' => 'x'])->assertStatus(400);
    }

    /** Idempotency: G2A retrying the same confirm call must never buy twice. */
    public function test_confirming_the_same_order_twice_does_not_purchase_twice(): void
    {
        $this->mappedProduct('1000001');
        $supplier = $this->fakeSupplier('relograde');
        $reservationId = $this->reserve([['product_id' => '1000001', 'quantity' => 1]])->json('reservation_id');

        $payload = ['reservation_id' => $reservationId, 'g2a_order_id' => 'ORD-DUP-1'];
        $this->asG2A()->postJson('/api/g2a/order', $payload)->assertOk();
        $this->asG2A()->postJson('/api/g2a/order', $payload)->assertOk();

        $this->assertSame(1, $supplier->orderCalls);
    }

    public function test_a_multi_item_order_returns_one_stock_entry_per_item(): void
    {
        $this->mappedProduct('1000001');
        $this->mappedProduct('1000002');
        $this->fakeSupplier('relograde');

        $reservationId = $this->reserve([
            ['product_id' => '1000001', 'quantity' => 1],
            ['product_id' => '1000002', 'quantity' => 1],
        ])->json('reservation_id');

        $response = $this->asG2A()
            ->postJson('/api/g2a/order', ['reservation_id' => $reservationId, 'g2a_order_id' => 'ORD-MULTI-1'])
            ->assertOk();

        $this->assertCount(2, $response->json('stock'));
    }

    // ----------------------------------------------------------- inventory

    public function test_inventory_for_a_ready_order_returns_the_key(): void
    {
        $this->mappedProduct('1000001');
        $this->fakeSupplier('relograde');
        $reservationId = $this->reserve([['product_id' => '1000001', 'quantity' => 1]])->json('reservation_id');
        $this->asG2A()->postJson('/api/g2a/order', ['reservation_id' => $reservationId, 'g2a_order_id' => 'ORD-INV-1']);

        $response = $this->asG2A()->getJson('/api/g2a/order/ORD-INV-1/inventory')->assertOk();

        $this->assertSame('CODE-1', $response->json('stock.0.inventory.0.value'));
    }

    public function test_inventory_for_an_unknown_order_is_404(): void
    {
        $this->asG2A()->getJson('/api/g2a/order/no-such-order/inventory')->assertStatus(404);
    }

    /**
     * The confirmed poll-until-ready flow: a held order (preflight issue
     * since fixed) becomes purchasable on a later GET /inventory poll,
     * through the exact same FulfilmentRecovery path the G2G retry button
     * uses -- not a second, bespoke retry mechanism.
     */
    public function test_inventory_polling_retries_a_held_order_and_eventually_returns_ready(): void
    {
        $product = $this->mappedProduct('1000001');
        $supplier = $this->fakeSupplier('relograde');
        $reservationId = $this->reserve([['product_id' => '1000001', 'quantity' => 1]])->json('reservation_id');

        // Stock disappears right before confirmation -- the order is held, not purchased.
        $product->supplierOffers()->update(['stock_available' => false]);

        $this->asG2A()
            ->postJson('/api/g2a/order', ['reservation_id' => $reservationId, 'g2a_order_id' => 'ORD-RETRY-1'])
            ->assertStatus(202);

        $this->assertSame(0, $supplier->orderCalls);

        // The first poll still finds no stock.
        $this->asG2A()->getJson('/api/g2a/order/ORD-RETRY-1/inventory')->assertStatus(202);

        // Stock returns before the next poll.
        $product->supplierOffers()->update(['stock_available' => true]);

        $this->asG2A()->getJson('/api/g2a/order/ORD-RETRY-1/inventory')->assertOk();
        $this->assertSame(1, $supplier->orderCalls);
    }

    /** A supplier that goes silent (may have already charged) must never be auto-retried. */
    public function test_inventory_polling_never_auto_retries_an_unknown_order(): void
    {
        $this->mappedProduct('1000001');
        $supplier = $this->fakeSilentSupplier('relograde');
        $reservationId = $this->reserve([['product_id' => '1000001', 'quantity' => 1]])->json('reservation_id');

        $this->asG2A()->postJson('/api/g2a/order', ['reservation_id' => $reservationId, 'g2a_order_id' => 'ORD-SILENT-1'])
            ->assertStatus(202);

        $this->asG2A()->getJson('/api/g2a/order/ORD-SILENT-1/inventory')->assertStatus(202);

        $this->assertSame(1, $supplier->orderCalls, 'Exactly the one original attempt -- never retried automatically.');
    }

    // --------------------------------------------------------- no hardcoding

    /** The mapping is read entirely from MarketplaceListing -- nothing here is tied to a specific product. */
    public function test_a_different_mapped_product_id_resolves_to_its_own_product(): void
    {
        $this->mappedProduct('555555');
        $this->fakeSupplier('relograde');

        $reservationId = $this->reserve([['product_id' => '555555', 'quantity' => 1]])->json('reservation_id');
        $response = $this->asG2A()
            ->postJson('/api/g2a/order', ['reservation_id' => $reservationId, 'g2a_order_id' => 'ORD-ANY-1'])
            ->assertOk();

        $this->assertSame('555555', $response->json('stock.0.product_id'));
    }
}
