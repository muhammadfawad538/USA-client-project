<?php

namespace Tests\Feature;

use App\Models\MarketplaceListing;
use App\Models\Product;
use App\Models\SupplierProductOffer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * What the dashboard reports.
 *
 * It counted suppliers from the legacy `suppliers` table, which the multi-supplier
 * work never populates, so it showed zero while four connectors were configured and
 * importing. The other figures named one marketplace or one supplier at a time,
 * which stopped being true some weeks ago.
 */
class DashboardStatsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response([], 200)]);
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function dashboard()
    {
        return $this->actingAs($this->admin())->get(route('admin.dashboard'));
    }

    /**
     * The bug. Suppliers come from the connector registry, which is the only thing
     * that knows what is actually wired up.
     */
    public function test_it_counts_connected_suppliers_not_the_empty_legacy_table(): void
    {
        $expected = count(app(\App\Services\Suppliers\SupplierRegistry::class)->configured());

        $this->dashboard()->assertOk()->assertViewHas('totalSuppliers', $expected);
        $this->assertGreaterThan(0, $expected, 'Connectors are configured, so this must not be zero');
    }

    /** Listings are reported per marketplace, because each is enabled separately. */
    public function test_listings_are_counted_per_marketplace(): void
    {
        $product = Product::create(['slug' => 'p1', 'name' => 'Product 1']);

        MarketplaceListing::create(['product_id' => $product->id, 'marketplace' => 'g2g', 'is_enabled' => true]);

        $counts = $this->dashboard()->assertOk()->viewData('listingsByMarketplace');

        $this->assertSame(1, $counts['g2g'] ?? 0);
        $this->assertSame(0, $counts['g2a'] ?? 0, 'Enabling one marketplace says nothing about the other');
    }

    /** A disabled listing is not a live one. */
    public function test_a_disabled_listing_is_not_counted(): void
    {
        $product = Product::create(['slug' => 'p2', 'name' => 'Product 2']);
        MarketplaceListing::create(['product_id' => $product->id, 'marketplace' => 'g2g', 'is_enabled' => false]);

        $this->assertSame(0, $this->dashboard()->viewData('listingsByMarketplace')['g2g'] ?? 0);
    }

    /**
     * Products nobody supplies cannot be sold, and a catalogue that quietly
     * contains them overstates what is sellable.
     */
    public function test_it_reports_products_with_no_supplier_stock(): void
    {
        $sourced = Product::create(['slug' => 'sourced', 'name' => 'Sourced']);
        SupplierProductOffer::create([
            'product_id'      => $sourced->id,
            'supplier_key'    => 'relograde',
            'supplier_sku'    => 'sku-1',
            'cost_price'      => 5.00,
            'currency'        => 'EUR',
            'stock_available' => true,
            'is_paused'       => false,
        ]);

        Product::create(['slug' => 'orphan', 'name' => 'Orphan']);

        $this->dashboard()->assertOk()->assertViewHas('unsourcedProducts', 1);
    }

    /** An offer nobody can fulfil does not make a product sourced. */
    public function test_an_out_of_stock_offer_does_not_count_as_supply(): void
    {
        $product = Product::create(['slug' => 'p3', 'name' => 'Product 3']);
        SupplierProductOffer::create([
            'product_id'      => $product->id,
            'supplier_key'    => 'relograde',
            'supplier_sku'    => 'sku-2',
            'cost_price'      => 5.00,
            'currency'        => 'EUR',
            'stock_available' => false,
            'is_paused'       => false,
        ]);

        $this->dashboard()->assertOk()->assertViewHas('unsourcedProducts', 1);
    }

    public function test_it_reports_open_alerts(): void
    {
        app(\App\Services\AdminAlertService::class)->orderFailed('ORDER-1', 'Something went wrong');

        $this->dashboard()->assertOk()->assertViewHas('openAlerts', 1);
    }

    /** The screen must not name one marketplace or one supplier any more. */
    public function test_the_labels_are_no_longer_single_supplier(): void
    {
        $html = $this->dashboard()->assertOk()->getContent();

        $this->assertStringContainsString('Connected Suppliers', $html);
        $this->assertStringContainsString('Marketplace Orders', $html);
        $this->assertStringNotContainsString('Total Relograde Products', $html);
        $this->assertStringNotContainsString('Total G2G Offers', $html);
    }
}
