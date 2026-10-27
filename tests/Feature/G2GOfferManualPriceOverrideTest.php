<?php

namespace Tests\Feature;

use App\Models\G2GOffer;
use App\Models\MarketplaceProductOverride;
use App\Models\Product;
use App\Models\User;
use App\Services\G2GService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * The client's own ask: being able to change a product's price for one
 * marketplace's offer by hand, without that change leaking into any other
 * marketplace's price for the same product.
 *
 * Editing a G2G offer's price already pushed it live to G2G, but nothing
 * made that survive the next automatic sync -- SyncProductToG2GJob always
 * recalculates from PricingEngine, which would silently revert it. This
 * pins the covering behaviour: a manual price edit here is recorded as a
 * g2g-scoped MarketplaceProductOverride, which PricingEngine now checks
 * before computing a price from markup rules.
 */
class G2GOfferManualPriceOverrideTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function offerWithMapping(): array
    {
        $product = Product::create([
            'slug'                => 'amazon-50-eur',
            'name'                => 'Amazon 50 EUR',
            'face_value_amount'   => 50.00,
            'face_value_currency' => 'EUR',
        ]);

        $offer = G2GOffer::create([
            'offer_id'          => 'G2GOFFER-PRICE-1',
            'product_id'        => 'g2g-product-abc',
            'service_id'        => 'g2g-service-abc',
            'brand_id'          => 'g2g-brand-abc',
            'offer_title'       => 'Amazon 50 EUR',
            'unit_price'        => 45.00,
            'currency'          => 'EUR',
            'offer_attributes'  => [['attribute_group_id' => 'real-group', 'attribute_id' => 'real-attribute']],
        ]);

        DB::table('g2g_product_mappings')->insert([
            'product_id'     => $product->id,
            'g2g_product_id' => 'g2g-product-abc',
            'g2g_offer_id'   => 'G2GOFFER-PRICE-1',
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        return [$product, $offer];
    }

    private function validPayload(array $overrides = []): array
    {
        return array_merge([
            'offer_title'          => 'Amazon 50 EUR',
            'description'          => 'A fifty euro Amazon gift card, delivered instantly.',
            'currency'             => 'EUR',
            'unit_price'           => 39.99,
            'api_qty'              => 10,
            'min_qty'              => 1,
            'low_stock_alert_qty'  => 2,
            'sales_territory_type' => 'global',
        ], $overrides);
    }

    public function test_editing_the_price_persists_a_g2g_scoped_override(): void
    {
        [$product, $offer] = $this->offerWithMapping();

        $this->mock(G2GService::class, function (MockInterface $m) use ($offer) {
            $m->shouldReceive('upsertOffer')->once()->andReturn(['payload' => ['offer_id' => $offer->offer_id]]);
        });

        $this->actingAs($this->admin())
            ->patchJson(route('admin.g2g.offers.update', $offer), $this->validPayload(['unit_price' => 39.99]))
            ->assertOk();

        $override = MarketplaceProductOverride::forMarketplace('g2g')
            ->where('product_id', $product->id)
            ->first();

        $this->assertNotNull($override);
        $this->assertSame(39.99, (float) $override->manual_price);
        $this->assertSame('EUR', $override->manual_price_currency);
    }

    public function test_the_persisted_override_does_not_affect_g2a_pricing(): void
    {
        [$product, $offer] = $this->offerWithMapping();

        $this->mock(G2GService::class, function (MockInterface $m) use ($offer) {
            $m->shouldReceive('upsertOffer')->once()->andReturn(['payload' => ['offer_id' => $offer->offer_id]]);
        });

        $this->actingAs($this->admin())
            ->patchJson(route('admin.g2g.offers.update', $offer), $this->validPayload(['unit_price' => 39.99]))
            ->assertOk();

        $g2a = app(\App\Services\Pricing\PricingEngine::class)->price($product->fresh(), ['marketplace' => 'g2a']);

        $this->assertNotSame(39.99, $g2a->listPrice);
    }
}
