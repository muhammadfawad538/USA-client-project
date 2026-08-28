<?php

namespace Tests\Feature;

use App\Models\MarketplaceOrder;
use App\Models\OrderDelivery;
use App\Services\Marketplaces\MarketplaceCurrency;
use App\Services\Suppliers\Data\DeliveredItem;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Orders belong to a marketplace, not to G2G.
 *
 * The client asked on 10 Aug whether the order system handles G2G, G2A and
 * marketplaces added later. It did not — the table, the model and the whole path
 * were named for G2G, and adding G2A would have meant a second parallel order
 * system that every screen and report then has to know about.
 */
class MarketplaceAgnosticOrdersTest extends TestCase
{
    use RefreshDatabase;

    public function test_orders_live_in_a_marketplace_neutral_table(): void
    {
        $this->assertTrue(Schema::hasTable('marketplace_orders'));
        $this->assertFalse(Schema::hasTable('g2g_orders'), 'The G2G-named table must be gone, not duplicated');
    }

    /** Existing rows came from G2G, and stay G2G without needing a backfill. */
    public function test_an_order_defaults_to_g2g(): void
    {
        $order = MarketplaceOrder::create(['order_id' => 'ORDER-1']);

        $this->assertSame('g2g', $order->fresh()->marketplace);
    }

    /**
     * The same reference on two marketplaces is two orders.
     *
     * Marketplaces issue their own references and nothing stops two of them
     * choosing the same string.
     */
    public function test_two_marketplaces_can_use_the_same_order_reference(): void
    {
        MarketplaceOrder::create(['marketplace' => 'g2g', 'order_id' => 'SHARED-REF']);
        MarketplaceOrder::create(['marketplace' => 'g2a', 'order_id' => 'SHARED-REF']);

        $this->assertSame(2, MarketplaceOrder::where('order_id', 'SHARED-REF')->count());
        $this->assertSame('g2a', MarketplaceOrder::reference('g2a', 'SHARED-REF')->value('marketplace'));
    }

    /**
     * Within one marketplace the reference is still unique. This is what stops a
     * retried webhook creating a second order and buying twice, so it must survive
     * the move to a composite key.
     */
    public function test_one_marketplace_cannot_reuse_a_reference(): void
    {
        MarketplaceOrder::create(['marketplace' => 'g2g', 'order_id' => 'ORDER-DUP']);

        $this->expectException(UniqueConstraintViolationException::class);

        MarketplaceOrder::create(['marketplace' => 'g2g', 'order_id' => 'ORDER-DUP']);
    }

    public function test_orders_can_be_listed_per_marketplace(): void
    {
        MarketplaceOrder::create(['marketplace' => 'g2g', 'order_id' => 'G-1']);
        MarketplaceOrder::create(['marketplace' => 'g2g', 'order_id' => 'G-2']);
        MarketplaceOrder::create(['marketplace' => 'g2a', 'order_id' => 'A-1']);

        $this->assertSame(2, MarketplaceOrder::forMarketplace('g2g')->count());
        $this->assertSame(1, MarketplaceOrder::forMarketplace('g2a')->count());
        $this->assertSame(3, MarketplaceOrder::count(), 'All marketplaces report together too');
    }

    /** Deliveries follow the order, so they are scoped the same way. */
    public function test_deliveries_are_tied_to_the_marketplace_and_the_reference(): void
    {
        $g2g = MarketplaceOrder::create(['marketplace' => 'g2g', 'order_id' => 'SHARED-REF']);
        $g2a = MarketplaceOrder::create(['marketplace' => 'g2a', 'order_id' => 'SHARED-REF']);

        foreach ([['g2g', 'G2G-KEY'], ['g2a', 'G2A-KEY']] as [$marketplace, $value]) {
            OrderDelivery::create([
                'marketplace'     => $marketplace,
                'order_reference' => 'SHARED-REF',
                'delivery_type'   => DeliveredItem::TYPE_TEXT_CODE,
                'delivery_value'  => $value,
            ]);
        }

        $this->assertSame('G2G-KEY', $g2g->deliveries()->sole()->delivery_value);
        $this->assertSame('G2A-KEY', $g2a->deliveries()->sole()->delivery_value);
    }

    public function test_a_marketplace_is_named_for_display(): void
    {
        $this->assertSame('G2G', (new MarketplaceOrder(['marketplace' => 'g2g']))->marketplaceLabel());
        $this->assertSame('G2A', (new MarketplaceOrder(['marketplace' => 'g2a']))->marketplaceLabel());
        // A marketplace added later is still readable without a code change.
        $this->assertSame('KINGUIN', (new MarketplaceOrder(['marketplace' => 'kinguin']))->marketplaceLabel());
    }

    /** Orders held back for an unknown currency can be found and fixed. */
    public function test_unresolved_currency_orders_can_be_listed(): void
    {
        MarketplaceOrder::create(['order_id' => 'OK-1', 'currency' => 'AUD', 'currency_unresolved' => false]);
        MarketplaceOrder::create(['order_id' => 'BAD-1', 'currency' => null, 'currency_unresolved' => true]);

        $this->assertSame(['BAD-1'], MarketplaceOrder::currencyUnresolved()->pluck('order_id')->all());
    }

    // ------------------------------------------------- one currency resolver

    /**
     * There is one implementation of "what currency was this paid in", shared by
     * every path that records an order. Three separate copies with three different
     * fallbacks — 'USD', 'MYR' and 'eur' — is what caused the over-reporting.
     */
    public function test_the_currency_resolver_is_shared_and_has_no_fallback(): void
    {
        $this->assertSame('AUD', MarketplaceCurrency::resolve(['checkout_currency' => 'aud']));
        $this->assertSame('GBP', MarketplaceCurrency::resolve(['offer_currency' => 'GBP']));
        $this->assertNull(MarketplaceCurrency::resolve([]));
        $this->assertNull(MarketplaceCurrency::resolve(['checkout_currency' => 'DOLLARS']));
    }

    /** Checkout beats offer beats the generic field. */
    public function test_the_currency_resolver_prefers_what_the_buyer_checked_out_in(): void
    {
        $this->assertSame('AUD', MarketplaceCurrency::resolve([
            'checkout_currency' => 'AUD',
            'offer_currency'    => 'USD',
            'currency'          => 'EUR',
        ]));
    }

    /**
     * No path may reintroduce a default. Grepping for it is crude, but a fallback
     * added back in any one of these files is exactly the reported defect
     * returning, and it would not otherwise fail a test.
     */
    public function test_no_order_path_hardcodes_a_currency_fallback(): void
    {
        $paths = [
            app_path('Http/Controllers/Webhook/G2GWebhookController.php'),
            app_path('Jobs/ProcessG2GOrdersSync.php'),
            app_path('Services/Marketplaces/MarketplaceCurrency.php'),
        ];

        foreach ($paths as $path) {
            $source = file_get_contents($path);

            // e.g. ?? 'USD'  or  ?: "MYR"  — a currency conjured where none was given.
            $this->assertDoesNotMatchRegularExpression(
                '/\?\?\s*[\'"](?:USD|EUR|MYR|AUD|GBP|usd|eur|myr|aud|gbp)[\'"]/',
                $source,
                basename($path).' supplies a currency the marketplace never stated'
            );
        }
    }
}
