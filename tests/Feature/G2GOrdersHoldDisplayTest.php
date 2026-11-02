<?php

namespace Tests\Feature;

use App\Models\MarketplaceOrder;
use App\Models\Product;
use App\Models\Settings;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery\MockInterface;
use Tests\Support\FakesSuppliers;
use Tests\TestCase;

/**
 * Tests for hold code, held-since time and next-step display on the G2G Orders screen.
 */
class G2GOrdersHoldDisplayTest extends TestCase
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

        $this->mock(\App\Services\G2GService::class, fn (MockInterface $m) => $m->shouldReceive('storeProfile')->andReturn([]));
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function callDataEndpoint(array $filters = []): array
    {
        $response = $this->actingAs($this->admin())->withoutVite()->getJson(route('admin.g2g.orders.data'), $filters);
        $response->assertOk();
        return $response->json('data');
    }

    private function createOrder(array $attributes): MarketplaceOrder
    {
        $defaults = [
            'marketplace'       => MarketplaceOrder::MARKETPLACE_G2G,
            'order_id'          => 'ORD-' . strtoupper(bin2hex(random_bytes(4))),
            'order_status'       => 'paid',
            'amount'            => 60.00,
            'unit_price'         => 60.00,
            'purchased_qty'      => 1,
            'currency'          => 'EUR',
            'checkout_currency' => 'EUR',
            'product_id'         => 'probe-product',
            'payment_confirmed_at' => now(),
        ];

        $attrs = array_merge($defaults, $attributes);

        $order = MarketplaceOrder::create($attrs);

        // fulfillment_* columns are not fillable - must use forceFill
        $fulfillmentAttrs = array_intersect_key($attributes, array_flip([
            'fulfillment_status',
            'fulfillment_error',
            'fulfillment_hold_code',
            'fulfillment_held_at',
            'fulfillment_supplier',
            'fulfillment_reference',
            'fulfillment_claimed_at',
        ]));

        if ($fulfillmentAttrs) {
            $order->forceFill($fulfillmentAttrs)->save();
        }

        return $order;
    }

    // ------------------------------------------------------------------------
    // Held orders (fulfillment_status = 'held') - show hold code, held_at, next step with retry
    // ------------------------------------------------------------------------

    public function test_held_order_shows_hold_code_held_at_and_next_step_with_retry(): void
    {
        $order = $this->createOrder([
            'fulfillment_status' => 'held',
            'fulfillment_error'  => 'No product of ours is mapped',
            'fulfillment_hold_code' => 'MAPPING_MISSING',
            'fulfillment_held_at'    => now()->subMinutes(5),
        ]);

        $data = $this->callDataEndpoint();

        $row = collect($data)->firstWhere('order_id', $order->order_id);
        $this->assertNotNull($row);
        $this->assertStringContainsString('No Mapping', $row['fulfillment']);
        $this->assertStringContainsString('Held since:', $row['fulfillment']);
        $this->assertStringContainsString('Fix the product mapping, then retry.', $row['fulfillment']);
    }

    public function test_mapping_missing_held_directly_created(): void
    {
        $order = $this->createOrder([
            'fulfillment_status' => 'held',
            'fulfillment_error'  => 'No product mapped',
            'fulfillment_hold_code' => 'MAPPING_MISSING',
            'fulfillment_held_at'    => now()->subMinutes(5),
        ]);

        $data = $this->callDataEndpoint();

        $row = collect($data)->firstWhere('order_id', $order->order_id);
        $this->assertStringContainsString('No Mapping', $row['fulfillment']);
        $this->assertStringContainsString('Held since:', $row['fulfillment']);
        $this->assertStringContainsString('Fix the product mapping, then retry.', $row['fulfillment']);
    }

    public function test_mapping_ambiguous_held_directly_created(): void
    {
        $order = $this->createOrder([
            'fulfillment_status' => 'held',
            'fulfillment_error'  => 'covers X of our listings',
            'fulfillment_hold_code' => 'MAPPING_AMBIGUOUS',
            'fulfillment_held_at'    => now()->subMinutes(5),
        ]);

        $data = $this->callDataEndpoint();

        $row = collect($data)->firstWhere('order_id', $order->order_id);
        $this->assertStringContainsString('Ambiguous Mapping', $row['fulfillment']);
        $this->assertStringContainsString('Held since:', $row['fulfillment']);
        $this->assertStringContainsString('Disambiguate the offer, then retry.', $row['fulfillment']);
    }

    public function test_product_deleted_held_directly_created(): void
    {
        $order = $this->createOrder([
            'fulfillment_status' => 'held',
            'fulfillment_error'  => 'listing points at a product that no longer exists',
            'fulfillment_hold_code' => 'PRODUCT_DELETED',
            'fulfillment_held_at'    => now()->subMinutes(5),
        ]);

        $data = $this->callDataEndpoint();

        $row = collect($data)->firstWhere('order_id', $order->order_id);
        $this->assertStringContainsString('Product Deleted', $row['fulfillment']);
        $this->assertStringContainsString('Restore or remap the product, then retry.', $row['fulfillment']);
    }

    public function test_denomination_mismatch_held_directly_created(): void
    {
        $order = $this->createOrder([
            'fulfillment_status' => 'held',
            'fulfillment_error'  => 'listed on the marketplace as 5 EUR but the product is now 50 EUR',
            'fulfillment_hold_code' => 'DENOMINATION_MISMATCH',
            'fulfillment_held_at'    => now()->subMinutes(5),
        ]);

        $data = $this->callDataEndpoint();

        $row = collect($data)->firstWhere('order_id', $order->order_id);
        $this->assertStringContainsString('Denomination Mismatch', $row['fulfillment']);
        $this->assertStringContainsString('Update listing or product to match, then retry.', $row['fulfillment']);
    }

    public function test_quantity_over_cap_held_directly_created(): void
    {
        $order = $this->createOrder([
            'fulfillment_status' => 'held',
            'fulfillment_error'  => 'above the max quantity that are purchased automatically',
            'fulfillment_hold_code' => 'QUANTITY_OVER_CAP',
            'fulfillment_held_at'    => now()->subMinutes(5),
        ]);

        $data = $this->callDataEndpoint();

        $row = collect($data)->firstWhere('order_id', $order->order_id);
        $this->assertStringContainsString('Qty Over Auto Cap', $row['fulfillment']);
        $this->assertStringContainsString('Check the quantity is genuine. If it is, buy manually or ask Awais about the cap.', $row['fulfillment']);
    }

    public function test_below_cost_held_directly_created(): void
    {
        $order = $this->createOrder([
            'fulfillment_status' => 'held',
            'fulfillment_error'  => 'loses money but costs too much to buy',
            'fulfillment_hold_code' => 'BELOW_COST',
            'fulfillment_held_at'    => now()->subMinutes(5),
        ]);

        $data = $this->callDataEndpoint();

        $row = collect($data)->firstWhere('order_id', $order->order_id);
        $this->assertStringContainsString('Below Cost', $row['fulfillment']);
        $this->assertStringContainsString('Check the price and supplier cost. Only retry if you accept this margin.', $row['fulfillment']);
    }

    public function test_currency_unresolved_held_directly_created(): void
    {
        $order = $this->createOrder([
            'fulfillment_status' => 'held',
            'fulfillment_error'  => 'did not state which currency',
            'fulfillment_hold_code' => 'CURRENCY_UNRESOLVED',
            'fulfillment_held_at'    => now()->subMinutes(5),
        ]);

        $data = $this->callDataEndpoint();

        $row = collect($data)->firstWhere('order_id', $order->order_id);
        $this->assertStringContainsString('Currency Unknown', $row['fulfillment']);
        $this->assertStringContainsString('The marketplace did not state a currency. Check the order on the marketplace and ask Awais before retrying.', $row['fulfillment']);
    }

    // ------------------------------------------------------------------------
    // Unknown orders (fulfillment_status = 'unknown') - show hold code, held_at, next step WITHOUT retry
    // ------------------------------------------------------------------------

    public function test_supplier_silence_unknown_never_shows_retry(): void
    {
        $order = $this->createOrder([
            'fulfillment_status' => 'unknown',
            'fulfillment_error'  => 'No confirmed response',
            'fulfillment_hold_code' => 'SUPPLIER_SILENCE',
            'fulfillment_held_at'    => now()->subMinutes(5),
        ]);

        $data = $this->callDataEndpoint();

        $row = collect($data)->firstWhere('order_id', $order->order_id);
        $this->assertStringContainsString('Supplier Silent', $row['fulfillment']);
        $this->assertStringContainsString('Check supplier account first — do not retry. Reconcile instead.', $row['fulfillment']);
        $this->assertStringNotContainsString('then retry', strtolower($row['fulfillment']));
    }

    public function test_unknown_hold_code_unknown_status_never_shows_retry(): void
    {
        $order = $this->createOrder([
            'fulfillment_status' => 'unknown',
            'fulfillment_error'  => 'Some weird error',
            'fulfillment_hold_code' => 'UNKNOWN',
            'fulfillment_held_at'    => now()->subMinutes(5),
        ]);

        $data = $this->callDataEndpoint();

        $row = collect($data)->firstWhere('order_id', $order->order_id);
        $this->assertStringContainsString('Unknown', $row['fulfillment']);
        $this->assertStringContainsString('Reason not recognised.', $row['fulfillment']);
        $this->assertStringContainsString('Do not retry until you know whether the supplier charged.', $row['fulfillment']);
        $this->assertStringNotContainsString('then retry', strtolower($row['fulfillment']));
    }

    // ------------------------------------------------------------------------
    // Non-held orders - no hold text, no errors
    // ------------------------------------------------------------------------

    public function test_purchased_order_shows_no_hold_text(): void
    {
        $order = $this->createOrder([
            'fulfillment_status' => 'purchased',
            'fulfillment_hold_code' => 'MAPPING_MISSING',
            'fulfillment_held_at'    => now(),
        ]);

        $data = $this->callDataEndpoint();

        $row = collect($data)->firstWhere('order_id', $order->order_id);
        $this->assertStringContainsString('Purchased', $row['fulfillment']);
        $this->assertStringNotContainsString('Held since:', $row['fulfillment']);
    }

    public function test_order_without_hold_code_shows_no_hold_text(): void
    {
        $order = $this->createOrder([
            'fulfillment_status' => 'purchased',
        ]);

        $data = $this->callDataEndpoint();

        $row = collect($data)->firstWhere('order_id', $order->order_id);
        $this->assertStringContainsString('Purchased', $row['fulfillment']);
        $this->assertStringNotContainsString('Held since:', $row['fulfillment']);
        $this->assertStringNotContainsString('Hold Reason', $row['fulfillment']);
    }

    public function test_claim_order_shows_no_hold_text(): void
    {
        $order = $this->createOrder([
            'fulfillment_status' => 'claimed',
            'fulfillment_hold_code' => 'MAPPING_MISSING',
            'fulfillment_held_at'    => now(),
        ]);

        $data = $this->callDataEndpoint();

        $row = collect($data)->firstWhere('order_id', $order->order_id);
        $this->assertStringContainsString('In progress', $row['fulfillment']);
        $this->assertStringNotContainsString('Held since:', $row['fulfillment']);
    }

    // ------------------------------------------------------------------------
    // G2A orders work the same way
    // ------------------------------------------------------------------------

    public function test_g2a_held_order_shows_hold_info(): void
    {
        $order = $this->createOrder([
            'marketplace'       => MarketplaceOrder::MARKETPLACE_G2A,
            'fulfillment_status' => 'held',
            'fulfillment_error'  => 'No product of ours is mapped',
            'fulfillment_hold_code' => 'MAPPING_MISSING',
            'fulfillment_held_at'    => now()->subMinutes(5),
        ]);

        $data = $this->callDataEndpoint();

        $row = collect($data)->firstWhere('order_id', $order->order_id);
        $this->assertNotNull($row);
        $this->assertStringContainsString('No Mapping', $row['fulfillment']);
        $this->assertStringContainsString('Fix the product mapping, then retry.', $row['fulfillment']);
        $this->assertStringContainsString('G2A', $row['marketplace']);
    }

    public function test_g2a_unknown_order_never_shows_retry(): void
    {
        $order = $this->createOrder([
            'marketplace'       => MarketplaceOrder::MARKETPLACE_G2A,
            'fulfillment_status' => 'unknown',
            'fulfillment_error'  => 'Supplier went quiet',
            'fulfillment_hold_code' => 'SUPPLIER_SILENCE',
            'fulfillment_held_at'    => now()->subMinutes(5),
        ]);

        $data = $this->callDataEndpoint();

        $row = collect($data)->firstWhere('order_id', $order->order_id);
        $this->assertStringContainsString('Supplier Silent', $row['fulfillment']);
        $this->assertStringContainsString('Check supplier account first — do not retry. Reconcile instead.', $row['fulfillment']);
        $this->assertStringContainsString('G2A', $row['marketplace']);
    }

    // ------------------------------------------------------------------------
    // Full error display on detail view
    // ------------------------------------------------------------------------

    public function test_held_order_with_long_error_shows_full_error_on_detail(): void
    {
        $longError = str_repeat('This is a very long error message that exceeds ninety characters so it should not be truncated. ', 2);
        $this->assertGreaterThan(90, strlen($longError));

        $order = $this->createOrder([
            'fulfillment_status' => 'held',
            'fulfillment_error'  => $longError,
            'fulfillment_hold_code' => 'MAPPING_MISSING',
            'fulfillment_held_at'    => now()->subMinutes(5),
        ]);

        $response = $this->actingAs($this->admin())->withoutVite()->get(route('admin.g2g.orders.view', $order->id));
        $response->assertOk();

        $html = $response->getContent();
        $this->assertStringContainsString('Full Error', $html);
        $this->assertStringContainsString($longError, $html);
        $this->assertStringContainsString('white-space: pre-wrap', $html);
        $this->assertStringContainsString('word-break: break-word', $html);
    }

    public function test_held_order_without_error_does_not_show_full_error_block(): void
    {
        $order = $this->createOrder([
            'fulfillment_status' => 'held',
            'fulfillment_error'  => '',
            'fulfillment_hold_code' => 'MAPPING_MISSING',
            'fulfillment_held_at'    => now()->subMinutes(5),
        ]);

        $response = $this->actingAs($this->admin())->withoutVite()->get(route('admin.g2g.orders.view', $order->id));
        $response->assertOk();

        $html = $response->getContent();
        $this->assertStringNotContainsString('Full Error', $html);
    }
}