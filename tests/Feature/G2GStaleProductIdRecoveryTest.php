<?php

namespace Tests\Feature;

use App\Jobs\SyncProductToG2GJob;
use App\Models\G2GBrand;
use App\Models\G2GCategory;
use App\Models\G2GProductMapping;
use App\Models\MarketplaceListing;
use App\Models\Product;
use App\Models\SupplierProductOffer;
use App\Services\Exceptions\G2GProductNotFoundException;
use App\Services\G2GProductMatcher;
use App\Services\G2GService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A mapping's g2g_product_id was trusted forever once set, with no check that G2G
 * still recognises it. G2G periodically retires/replaces catalog listings, so a
 * product matched once would 404 on every sync after that, with no way back except
 * a manual database fix -- this is what the client saw as DoorDash and Airbnb
 * "worked before but fail now". These tests cover the recovery: a 404 against a
 * cached id clears it and re-matches exactly once, never more.
 */
class G2GStaleProductIdRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private function product(string $name = 'Netflix 25 USD'): Product
    {
        $product = Product::create([
            'slug'       => str($name)->slug()->value(),
            'name'       => $name,
            'category'   => 'Gift Card',
            'brand_slug' => 'netflix',
        ]);

        SupplierProductOffer::create([
            'product_id'      => $product->id,
            'supplier_key'    => 'relograde',
            'supplier_sku'    => 'sku-1',
            'cost_price'      => 10.00,
            'currency'        => 'USD',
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

        return $product;
    }

    /** A category the product's own "Gift Card" tag will confidently match, and a
     *  brand matching its brand_slug -- both needed so G2GProduct::updateOrCreate()'s
     *  NOT NULL brand_id can be satisfied during re-matching. */
    private function seedConfidentCategory(): void
    {
        G2GCategory::create([
            'category_id'   => 'cat-1',
            'service_id'    => 'svc-1',
            'category_name' => 'Gift Card',
        ]);

        G2GBrand::create([
            'service_id' => 'svc-1',
            'brand_id'   => 'brand-1',
            'brand_name' => 'Netflix',
        ]);
    }

    private function confidentMatcherResult(string $productId, string $name = 'Fresh Product'): array
    {
        return [
            'product'   => ['product_id' => $productId, 'product_name' => $name],
            'score'     => 1.0,
            'confident' => true,
            'reason'    => 'test fixture: confident match',
            'runner_up' => null,
            'parsed'    => [],
        ];
    }

    // -------------------------------------------------------- valid cached id

    public function test_an_existing_valid_product_id_syncs_normally_without_rematching(): void
    {
        $product = $this->product();

        $mapping = G2GProductMapping::create([
            'product_id'     => $product->id,
            'g2g_product_id' => 'still-good-id',
        ]);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('productAttributes')
                ->once()
                ->with('still-good-id', \Mockery::any())
                ->andReturn(['payload' => ['attribute_group_list' => []]]);

            $mock->shouldReceive('upsertOffer')
                ->once()
                ->andReturn(['payload' => ['offer_id' => 'offer-1']]);

            // A still-valid cached id must never trigger a re-match.
            $mock->shouldNotReceive('products');
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $mapping->refresh();
        $this->assertSame('still-good-id', $mapping->g2g_product_id);
        $this->assertSame('synced', $mapping->status);
    }

    // ------------------------------------------------------- stale id, 404

    public function test_a_stale_product_id_is_cleared_and_the_product_is_rematched(): void
    {
        $this->seedConfidentCategory();
        $product = $this->product();

        $mapping = G2GProductMapping::create([
            'product_id'      => $product->id,
            'g2g_product_id'  => 'dead-id',
            'g2g_category_id' => 'cat-1',
        ]);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('productAttributes')
                ->once()
                ->with('dead-id', \Mockery::any())
                ->andThrow(new G2GProductNotFoundException('dead-id'));

            $mock->shouldReceive('products')
                ->andReturn(['payload' => ['product_list' => [
                    ['product_id' => 'fresh-id', 'product_name' => 'Netflix 25 USD'],
                ]]]);

            $mock->shouldReceive('productAttributes')
                ->once()
                ->with('fresh-id', \Mockery::any())
                ->andReturn(['payload' => ['attribute_group_list' => []]]);

            $mock->shouldReceive('upsertOffer')
                ->once()
                ->andReturn(['payload' => ['offer_id' => 'offer-2']]);
        });

        $this->mock(G2GProductMatcher::class, function ($mock) {
            $mock->shouldReceive('match')
                ->once()
                ->andReturn($this->confidentMatcherResult('fresh-id'));
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $mapping->refresh();
        $this->assertSame('fresh-id', $mapping->g2g_product_id, 'The newly matched id must replace the stale one.');
        $this->assertSame('synced', $mapping->status);
        $this->assertNull($mapping->error);
    }

    // ------------------------------------------------------- no infinite loop

    /** If the retry's freshly matched id also fails, the job must not try a third time. */
    public function test_a_second_failure_after_rematching_does_not_retry_again(): void
    {
        $this->seedConfidentCategory();
        $product = $this->product();

        $mapping = G2GProductMapping::create([
            'product_id'      => $product->id,
            'g2g_product_id'  => 'dead-id',
            'g2g_category_id' => 'cat-1',
        ]);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('productAttributes')
                ->once()
                ->with('dead-id', \Mockery::any())
                ->andThrow(new G2GProductNotFoundException('dead-id'));

            $mock->shouldReceive('products')
                ->andReturn(['payload' => ['product_list' => [
                    ['product_id' => 'also-dead-id', 'product_name' => 'Netflix 25 USD'],
                ]]]);

            // The retry's own attempt also 404s -- this must be the last call.
            $mock->shouldReceive('productAttributes')
                ->once()
                ->with('also-dead-id', \Mockery::any())
                ->andThrow(new G2GProductNotFoundException('also-dead-id'));

            $mock->shouldNotReceive('upsertOffer');
        });

        $this->mock(G2GProductMatcher::class, function ($mock) {
            $mock->shouldReceive('match')
                ->once()
                ->andReturn($this->confidentMatcherResult('also-dead-id'));
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $mapping->refresh();
        $this->assertSame('failed', $mapping->status);
        // Whatever the retry resolved is kept (pre-existing behaviour, unchanged by
        // this fix: the generic failure handler always keeps the last id it worked
        // out rather than discarding it, so the next run and the webhook lookup are
        // not left with nothing). The point of this test is the call counts above:
        // productAttributes was hit exactly twice total, never a third time.
        $this->assertSame('also-dead-id', $mapping->g2g_product_id);
    }

    /** No confident replacement at all: fails cleanly, does not loop trying to match again. */
    public function test_no_confident_rematch_fails_cleanly_without_looping(): void
    {
        $this->seedConfidentCategory();
        $product = $this->product();

        $mapping = G2GProductMapping::create([
            'product_id'      => $product->id,
            'g2g_product_id'  => 'dead-id',
            'g2g_category_id' => 'cat-1',
        ]);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('productAttributes')
                ->once()
                ->with('dead-id', \Mockery::any())
                ->andThrow(new G2GProductNotFoundException('dead-id'));

            // The three-tier catalog fallback (service+brand, then brand+category,
            // then category alone) legitimately calls this more than once when every
            // tier comes back empty -- that's pre-existing, unrelated behaviour.
            $mock->shouldReceive('products')
                ->andReturn(['payload' => ['product_list' => []]]);

            $mock->shouldNotReceive('upsertOffer');
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $mapping->refresh();
        $this->assertSame('failed', $mapping->status);
        $this->assertNull($mapping->g2g_product_id);
        $this->assertStringContainsString('no longer exists', $mapping->error ?? '');
    }

    /** A freshly matched id (never cached) that 404s is not treated as staleness. */
    public function test_a_freshly_matched_id_that_404s_is_not_retried(): void
    {
        $this->seedConfidentCategory();
        $product = $this->product();

        $mapping = G2GProductMapping::create([
            'product_id'      => $product->id,
            'g2g_category_id' => 'cat-1',
        ]);

        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('products')
                ->once()
                ->andReturn(['payload' => ['product_list' => [
                    ['product_id' => 'brand-new-id', 'product_name' => 'Netflix 25 USD'],
                ]]]);

            $mock->shouldReceive('productAttributes')
                ->once()
                ->with('brand-new-id', \Mockery::any())
                ->andThrow(new G2GProductNotFoundException('brand-new-id'));

            $mock->shouldNotReceive('upsertOffer');
        });

        $this->mock(G2GProductMatcher::class, function ($mock) {
            $mock->shouldReceive('match')
                ->once()
                ->andReturn($this->confidentMatcherResult('brand-new-id'));
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        $mapping->refresh();
        $this->assertSame('failed', $mapping->status);
    }
}
