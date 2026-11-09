<?php

namespace Tests\Feature;

use App\Models\MarketplaceOrder;
use App\Models\Product;
use App\Models\Settings;
use App\Models\SupplierProductOffer;
use App\Services\G2GService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery\MockInterface;
use Tests\Support\FakesSuppliers;
use Tests\TestCase;

/**
 * That the system buys the product it actually sold.
 *
 * The client's largest worry, in their words: how do we ensure the system purchases
 * the correct product from the supplier so the right thing reaches the customer.
 *
 * One link decides it. A G2G catalogue product is a *brand*, not a denomination, so
 * several of our listings sit under one G2G product id: Amazon 5, 10, 25 and 50 EUR
 * are all "Amazon Gift Card". Resolving an incoming order by that id alone picks
 * whichever of them the database returns first, which is how a customer pays for 50
 * and is sent 5. The order carries the offer id, which names the exact listing, and
 * that is what is matched on.
 *
 * Every check here refuses rather than guesses, and refuses before the fulfilment
 * claim is taken so the order can still be bought once a person has looked at it.
 */
class PurchaseSafeguardTest extends TestCase
{
    use FakesSuppliers;
    use RefreshDatabase;

    private const SECRET   = 'test-webhook-secret';
    private const HOOK_URL = 'https://digvault.test/api/webhooks/g2g/orders';
    private const SELLER   = 'seller-123';
    private const BRAND    = 'g2g-amazon-brand';

    protected function setUp(): void
    {
        parent::setUp();

        Settings::create(['key' => 'g2g_webhook_secret', 'value' => self::SECRET]);
        Settings::create(['key' => 'g2g_webhook_path', 'value' => self::HOOK_URL]);

        $this->mock(G2GService::class, fn (MockInterface $m) => $m->shouldReceive('storeProfile')->andReturn([]));
    }

    /** One of our listings: a denomination of a brand, listed under a G2G offer. */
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

        // A routable offer, because fulfilment is routed now: the offer is what says
        // who can supply this and at what price.
        SupplierProductOffer::create([
            'product_id'      => $product->id,
            'supplier_key'    => 'relograde',
            'supplier_sku'    => $attributes['slug'],
            'cost_price'      => $attributes['cost'],
            'cost_price_usd'  => $attributes['cost'],
            'currency'        => 'EUR',
            'stock_available' => true,
        ]);

        DB::table('g2g_product_mappings')->insert([
            'product_id'          => $product->id,
            'g2g_product_id'      => self::BRAND,
            'g2g_offer_id'        => $attributes['offer_id'],
            'supplier_cost'       => $attributes['cost'],
            'face_value_amount'   => $attributes['listed_face_value'] ?? $attributes['face_value'],
            'face_value_currency' => $attributes['listed_currency'] ?? 'EUR',
            'created_at'          => now(),
            'updated_at'          => now(),
        ]);

        return $product;
    }

    /** The two denominations that make the ambiguity real. */
    private function twoDenominations(): array
    {
        return [
            $this->listing(['slug' => 'amazon-5-eur', 'name' => 'Amazon 5 EUR', 'face_value' => 5.00, 'cost' => 4.50, 'offer_id' => 'offer-5']),
            $this->listing(['slug' => 'amazon-50-eur', 'name' => 'Amazon 50 EUR', 'face_value' => 50.00, 'cost' => 45.00, 'offer_id' => 'offer-50']),
        ];
    }

    /** The supplier orders route to, and a record of what it was asked to buy. */
    private function supplier(): object
    {
        return $this->fakeSupplier('relograde');
    }

    private function sendOrder(array $overrides = [])
    {
        // event_type is the top-level field the switch in G2GWebhookController
        // routes on, not part of the inner order payload -- pulled out of
        // $overrides here so a caller can actually change it; left inside
        // $overrides it silently never reached array_merge below at all.
        $eventType = $overrides['event_type'] ?? 'order.confirmed';
        unset($overrides['event_type']);

        $payload = [
            'event_type' => $eventType,
            'payload'    => array_merge([
                'order_id'          => 'ORDER-1',
                'seller_id'         => self::SELLER,
                'order_status'      => 'paid',
                'amount'            => 60.00,
                'unit_price'        => 60.00,
                'purchased_qty'     => 1,
                'product_id'        => self::BRAND,
                'offer_id'          => 'offer-50',
                'checkout_currency' => 'EUR',
            ], $overrides),
        ];

        $timestamp = '1700000000';
        $canonical = self::HOOK_URL.self::SELLER.$timestamp;

        return $this->postJson('/api/webhooks/g2g/orders', $payload, [
            'g2g-signature' => hash_hmac('sha256', $canonical, self::SECRET),
            'g2g-timestamp' => $timestamp,
        ]);
    }

    private function order(string $id = 'ORDER-1'): ?MarketplaceOrder
    {
        return MarketplaceOrder::reference(MarketplaceOrder::MARKETPLACE_G2G, $id)->first();
    }

    private function lastPurchaseLog(): ?object
    {
        return DB::table('sync_logs')->where('type', 'order_purchase')->orderByDesc('id')->first();
    }

    // ----------------------------------------------- when a purchase may fire

    /**
     * order.created means a buyer placed the order, not that they paid --
     * G2G's own event description. Buying on this event spent money on
     * orders nobody had actually paid for yet; this is the bug the client
     * reported directly (a held G2G order with no supplier purchase behind
     * it at all). order.created must only ever save the order record.
     */
    public function test_order_created_alone_never_triggers_a_purchase(): void
    {
        $this->twoDenominations();
        $supplier = $this->supplier();

        $this->sendOrder(['event_type' => 'order.created', 'offer_id' => 'offer-50'])->assertOk();

        $this->assertSame(0, $supplier->orderCalls);
        $this->assertNotNull($this->order(), 'The order is still saved locally');
        $this->assertNull($this->order()->fulfillment_status, 'Nothing was ever attempted');
    }

    /** order.confirmed -- "payment is confirmed" -- is the only correct trigger. */
    public function test_order_confirmed_is_what_actually_triggers_the_purchase(): void
    {
        $this->twoDenominations();
        $supplier = $this->supplier();

        $this->sendOrder(['event_type' => 'order.confirmed', 'offer_id' => 'offer-50'])->assertOk();

        $this->assertSame(1, $supplier->orderCalls);
    }

    /**
     * order.created arrives, is saved and not purchased; order.confirmed
     * follows and is what actually buys it -- the real sequence G2G sends.
     */
    public function test_order_created_then_confirmed_purchases_exactly_once(): void
    {
        $this->twoDenominations();
        $supplier = $this->supplier();

        $this->sendOrder(['event_type' => 'order.created', 'offer_id' => 'offer-50'])->assertOk();
        $this->assertSame(0, $supplier->orderCalls);

        $this->sendOrder(['event_type' => 'order.confirmed', 'offer_id' => 'offer-50'])->assertOk();
        $this->assertSame(1, $supplier->orderCalls);
    }

    // ------------------------------------------------- buying the right thing

    /** The whole point: the offer id names the denomination that was sold. */
    public function test_the_offer_id_decides_which_denomination_is_bought(): void
    {
        $this->twoDenominations();
        $supplier = $this->supplier();

        $this->sendOrder(['offer_id' => 'offer-50'])->assertOk();

        $this->assertSame(1, $supplier->orderCalls);
        $this->assertSame('amazon-50-eur', $supplier->orders[0]['sku']);
    }

    /** The same brand, the other denomination, from the same payload shape. */
    public function test_a_different_offer_buys_the_other_denomination(): void
    {
        $this->twoDenominations();
        $supplier = $this->supplier();

        $this->sendOrder(['offer_id' => 'offer-5', 'unit_price' => 6.00, 'amount' => 6.00])->assertOk();

        $this->assertSame(1, $supplier->orderCalls);
        $this->assertSame('amazon-5-eur', $supplier->orders[0]['sku']);
    }

    /**
     * Without the offer id there is nothing to tell the denominations apart, and the
     * old behaviour was to take whichever row came back first.
     */
    public function test_an_ambiguous_brand_is_held_rather_than_guessed(): void
    {
        $this->twoDenominations();
        $supplier = $this->supplier();

        $this->sendOrder(['offer_id' => null])->assertOk();

        $this->assertSame(0, $supplier->orderCalls);
        $this->assertSame('held', $this->order()->fulfillment_status);
        $this->assertStringContainsString('did not say which offer', $this->order()->fulfillment_error);
    }

    /** A brand with only one denomination is still unambiguous without an offer id. */
    public function test_a_single_listing_still_resolves_without_an_offer_id(): void
    {
        $this->listing(['slug' => 'amazon-50-eur', 'name' => 'Amazon 50 EUR', 'face_value' => 50.00, 'cost' => 45.00, 'offer_id' => 'offer-50']);
        $supplier = $this->supplier();

        $this->sendOrder(['offer_id' => null])->assertOk();

        $this->assertSame(1, $supplier->orderCalls);
    }

    public function test_an_unmapped_item_is_held(): void
    {
        $supplier = $this->supplier();

        $this->sendOrder()->assertOk();

        $this->assertSame(0, $supplier->orderCalls);
        $this->assertStringContainsString('No product of ours is mapped', $this->order()->fulfillment_error);
    }

    // ------------------------------------------------- still what was listed

    /**
     * A product edited after it was listed leaves the marketplace advertising one
     * thing and the supplier order buying another.
     */
    public function test_a_product_edited_since_listing_is_held(): void
    {
        $this->listing([
            'slug'              => 'amazon-50-eur',
            'name'              => 'Amazon 50 EUR',
            'face_value'        => 25.00,   // what the product is now
            'listed_face_value' => 50.00,   // what the marketplace is advertising
            'cost'              => 20.00,
            'offer_id'          => 'offer-50',
        ]);

        $supplier = $this->supplier();

        $this->sendOrder()->assertOk();

        $this->assertSame(0, $supplier->orderCalls);
        $this->assertStringContainsString('listed on the marketplace as 50.00 EUR', $this->order()->fulfillment_error);
    }

    /** A currency change counts as the same kind of drift. */
    public function test_a_currency_change_since_listing_is_held(): void
    {
        $this->listing([
            'slug'            => 'amazon-50',
            'name'            => 'Amazon 50',
            'face_value'      => 50.00,
            'listed_currency' => 'USD',
            'cost'            => 45.00,
            'offer_id'        => 'offer-50',
        ]);

        $supplier = $this->supplier();

        $this->sendOrder()->assertOk();

        $this->assertSame(0, $supplier->orderCalls);
        $this->assertSame('held', $this->order()->fulfillment_status);
    }

    // ------------------------------------------------------------- the money

    /** Supplier prices move. A sale that no longer covers its cost waits for a person. */
    public function test_an_order_that_would_lose_money_is_held(): void
    {
        // The check is off by default (client decision); this tests it when enabled.
        config(['services.fulfilment.refuse_below_cost' => true]);
        $this->listing(['slug' => 'amazon-50-eur', 'name' => 'Amazon 50 EUR', 'face_value' => 50.00, 'cost' => 62.00, 'offer_id' => 'offer-50']);
        $supplier = $this->supplier();

        $this->sendOrder(['unit_price' => 60.00])->assertOk();

        $this->assertSame(0, $supplier->orderCalls);
        $this->assertStringContainsString('loses money', $this->order()->fulfillment_error);
    }

    /** A thin margin is still a margin, and is fulfilled. */
    public function test_a_small_margin_is_still_bought(): void
    {
        $this->listing(['slug' => 'amazon-50-eur', 'name' => 'Amazon 50 EUR', 'face_value' => 50.00, 'cost' => 59.50, 'offer_id' => 'offer-50']);
        $supplier = $this->supplier();

        $this->sendOrder(['unit_price' => 60.00])->assertOk();

        $this->assertSame(1, $supplier->orderCalls);
    }

    /** An unusually large order is worth a glance before the wallet pays for it. */
    public function test_a_quantity_above_the_cap_is_held(): void
    {
        config(['services.fulfilment.max_auto_quantity' => 10]);
        $this->listing(['slug' => 'amazon-5-eur', 'name' => 'Amazon 5 EUR', 'face_value' => 5.00, 'cost' => 4.50, 'offer_id' => 'offer-5']);

        $supplier = $this->supplier();

        $this->sendOrder(['offer_id' => 'offer-5', 'purchased_qty' => 40, 'unit_price' => 6.00])->assertOk();

        $this->assertSame(0, $supplier->orderCalls);
        $this->assertStringContainsString('above the 10 that are purchased automatically', $this->order()->fulfillment_error);
    }

    public function test_a_quantity_within_the_cap_is_bought(): void
    {
        config(['services.fulfilment.max_auto_quantity' => 10]);
        $this->listing(['slug' => 'amazon-5-eur', 'name' => 'Amazon 5 EUR', 'face_value' => 5.00, 'cost' => 4.50, 'offer_id' => 'offer-5']);

        $supplier = $this->supplier();

        $this->sendOrder(['offer_id' => 'offer-5', 'purchased_qty' => 3, 'unit_price' => 6.00])->assertOk();

        $this->assertSame(1, $supplier->orderCalls);
    }

    // ---------------------------------------------------------- recoverable

    /**
     * A held order must stay purchasable.
     *
     * Everything here fails for a reason someone fixes: a mapping, a price, an
     * approval. Taking the fulfilment claim on the way out would lock the order into
     * "already sent to a supplier" and the retry would be refused as a double spend.
     */
    public function test_a_held_order_keeps_no_fulfilment_claim(): void
    {
        $this->twoDenominations();
        $this->supplier();

        $this->sendOrder(['offer_id' => null])->assertOk();

        $this->assertNull($this->order()->fulfillment_claimed_at);
    }

    /** And the reason is on the order, not only in the log file. */
    public function test_the_reason_is_recorded_where_an_operator_will_see_it(): void
    {
        $this->twoDenominations();
        $this->supplier();

        $this->sendOrder(['offer_id' => null])->assertOk();

        // The reason itself, not a prefix. An operator reading the sync log needs to
        // know what to fix, and "purchase held" alone tells them nothing.
        $this->assertStringContainsString('did not say which offer', $this->lastPurchaseLog()->message);
        $this->assertSame('failed', $this->lastPurchaseLog()->status);
        $this->assertNotEmpty($this->order()->fulfillment_error);
    }

    /** Nothing above may respond with an error: G2G retries anything that is not 200. */
    public function test_a_held_order_is_still_acknowledged_to_the_marketplace(): void
    {
        $this->twoDenominations();
        $this->supplier();

        $this->sendOrder(['offer_id' => null])->assertOk()->assertJson(['status' => 'success']);
    }
}
