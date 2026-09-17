<?php

namespace Tests\Feature;

use App\Jobs\SyncProductToG2GJob;
use App\Models\G2GOffer;
use App\Models\G2GProductMapping;
use App\Models\MarketplaceListing;
use App\Models\Product;
use App\Models\SupplierProductOffer;
use App\Services\G2GService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A successful push used to end at G2G's own database. Nothing wrote the offer
 * into marketplace_offers, so the Offers module -- which reads that table and
 * nothing else -- stayed blank, or showed stale/zero stock, until someone ran
 * Import Offers by hand. This is what closes that gap: the same job that pushes
 * the offer now also records it locally, in the same table and under the same
 * (marketplace, offer_id) identity ProcessG2GOffersSync already uses.
 */
class G2GOfferPersistenceTest extends TestCase
{
    use RefreshDatabase;

    private function product(string $name = '1-800-Flowers 75 USD'): Product
    {
        $product = Product::create([
            'slug' => str($name)->slug()->value(),
            'name' => $name,
        ]);

        SupplierProductOffer::create([
            'product_id'      => $product->id,
            'supplier_key'    => 'relograde',
            'supplier_sku'    => 'sku-1',
            'cost_price'      => 10.00,
            'currency'        => 'EUR',
            'stock_available' => true,
            'stock_quantity'  => 37,
            'is_paused'       => false,
        ]);

        MarketplaceListing::create([
            'product_id'  => $product->id,
            'marketplace' => MarketplaceListing::MARKETPLACE_G2G,
            'is_enabled'  => true,
            'status'      => MarketplaceListing::STATUS_LISTED,
        ]);

        G2GProductMapping::create([
            'product_id'     => $product->id,
            'g2g_product_id' => '28cae7ea-6158-4915-adc5-36283894af9e',
        ]);

        return $product;
    }

    private function fakeG2GService(string $offerId = 'G1789666408322GU'): void
    {
        $this->mock(G2GService::class, function ($mock) use ($offerId) {
            $mock->shouldReceive('productAttributes')
                ->andReturn(['payload' => ['attribute_group_list' => []]]);

            $mock->shouldReceive('upsertOffer')
                ->andReturn(['payload' => ['offer_id' => $offerId]]);
        });
    }

    public function test_a_successful_push_creates_a_local_offer_row(): void
    {
        $product = $this->product();
        $this->fakeG2GService('G1789666408322GU');

        dispatch_sync(new SyncProductToG2GJob($product));

        $offer = G2GOffer::where('marketplace', 'g2g')->where('offer_id', 'G1789666408322GU')->first();

        $this->assertNotNull($offer, 'The push should have written a row to marketplace_offers.');
        $this->assertSame('28cae7ea-6158-4915-adc5-36283894af9e', $offer->product_id);
        $this->assertSame(37, $offer->api_qty);
        $this->assertSame(37, $offer->available_qty);
        $this->assertSame('EUR', $offer->currency);
        $this->assertGreaterThan(0, (float) $offer->unit_price);
    }

    public function test_stock_persisted_matches_the_supplier_offer_not_zero(): void
    {
        $product = $this->product();
        $this->fakeG2GService('G-stock-check');

        dispatch_sync(new SyncProductToG2GJob($product));

        $offer = G2GOffer::where('offer_id', 'G-stock-check')->first();

        $this->assertNotSame(0, $offer->api_qty, 'Real stock must not be recorded as zero.');
        $this->assertSame(37, $offer->api_qty);
    }

    /** A second push to the same offer id updates the row rather than duplicating it. */
    public function test_re_pushing_the_same_offer_updates_rather_than_duplicates(): void
    {
        $product = $this->product();
        $this->fakeG2GService('G-repeat');

        dispatch_sync(new SyncProductToG2GJob($product));
        dispatch_sync(new SyncProductToG2GJob($product->fresh()));

        $this->assertSame(1, G2GOffer::where('offer_id', 'G-repeat')->count());
    }

    /** The Offers module's own query must be able to see the pushed row. */
    public function test_offers_module_query_returns_the_newly_pushed_offer(): void
    {
        $product = $this->product();
        $this->fakeG2GService('G1789666408322GU');

        dispatch_sync(new SyncProductToG2GJob($product));

        $found = G2GOffer::query()->latest()->where('offer_id', 'G1789666408322GU')->exists();

        $this->assertTrue($found, 'G2GOfferController::data() queries G2GOffer::query()->latest() with no other filter by default.');
    }

    /**
     * Import Offers reconciling the same offer afterwards must not create a second
     * row -- both paths key on the same (marketplace, offer_id) pair.
     */
    public function test_import_offers_after_a_push_does_not_duplicate_the_row(): void
    {
        $product = $this->product();
        $this->fakeG2GService('G-reconcile');

        dispatch_sync(new SyncProductToG2GJob($product));

        // Simulates what ProcessG2GOffersSync itself does on import: upsert keyed on
        // the same identity the push path now also writes under. (ProcessG2GOffersSync
        // itself keys its upsert on ['offer_id'] alone, which relies on MySQL ignoring
        // the given column list and matching any real unique-key collision -- it does
        // not match the table's actual (marketplace, offer_id) constraint, which is
        // why the equivalent call has to be written this way here to run on SQLite.)
        G2GOffer::upsert(
            [[
                'marketplace' => 'g2g',
                'offer_id'    => 'G-reconcile',
                'seller_id'   => 'seller-1',
                'product_id'  => '28cae7ea-6158-4915-adc5-36283894af9e',
                'service_id'  => 'svc-giftcards',
                'brand_id'    => 'brand-flowers',
                'currency'    => 'EUR',
                'unit_price'  => 12.00,
                'available_qty' => 37,
                'api_qty'     => 37,
                'created_at'  => now(),
                'updated_at'  => now(),
            ]],
            ['marketplace', 'offer_id'],
            ['seller_id', 'unit_price', 'available_qty', 'api_qty', 'updated_at']
        );

        $this->assertSame(1, G2GOffer::where('offer_id', 'G-reconcile')->count());
    }
}
