<?php

namespace Tests\Feature;

use App\Models\G2GOffer;
use App\Models\MarketplaceProductOverride;
use App\Models\Product;
use App\Models\User;
use App\Services\G2GService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * When an offer has no G2G attributes, the edit page should allow saving
 * local changes (price, stock, territory, etc.) without pushing to G2G.
 * The price override must still be persisted so future syncs respect it.
 */
class G2GOfferLocalSaveTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function offerWithoutAttributes(): G2GOffer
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
            'description'       => 'A fifty euro Amazon gift card, delivered instantly.',
            'unit_price'        => 45.00,
            'currency'          => 'EUR',
            'api_qty'           => 10,
            'min_qty'           => 1,
            'low_stock_alert_qty' => 2,
            'sales_territory_settings' => ['settings_type' => 'global', 'countries' => []],
            'offer_attributes'  => null, // No attributes
        ]);

        \DB::table('g2g_product_mappings')->insert([
            'product_id'     => $product->id,
            'g2g_product_id' => 'g2g-product-abc',
            'g2g_offer_id'   => 'G2GOFFER-PRICE-1',
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        return $offer;
    }

    private function offerWithAttributes(): G2GOffer
    {
        $product = Product::create([
            'slug'                => 'amazon-50-eur-2',
            'name'                => 'Amazon 50 EUR 2',
            'face_value_amount'   => 50.00,
            'face_value_currency' => 'EUR',
        ]);

        $offer = G2GOffer::create([
            'offer_id'          => 'G2GOFFER-PRICE-2',
            'product_id'        => 'g2g-product-abc',
            'service_id'        => 'g2g-service-abc',
            'brand_id'          => 'g2g-brand-abc',
            'offer_title'       => 'Amazon 50 EUR',
            'description'       => 'A fifty euro Amazon gift card, delivered instantly.',
            'unit_price'        => 45.00,
            'currency'          => 'EUR',
            'api_qty'           => 10,
            'min_qty'           => 1,
            'low_stock_alert_qty' => 2,
            'sales_territory_settings' => ['settings_type' => 'global', 'countries' => []],
            'offer_attributes'  => [['attribute_group_id' => 'real-group', 'attribute_id' => 'real-attribute']],
        ]);

        \DB::table('g2g_product_mappings')->insert([
            'product_id'     => $product->id,
            'g2g_product_id' => 'g2g-product-abc',
            'g2g_offer_id'   => 'G2GOFFER-PRICE-2',
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        return $offer;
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

    /** With attributes: behaves exactly as before, pushes to G2G. */
    public function test_with_attributes_pushes_to_g2g(): void
    {
        $offer = $this->offerWithAttributes();

        $this->mock(G2GService::class, function (MockInterface $m) use ($offer) {
            $m->shouldReceive('upsertOffer')->once()->andReturn(['payload' => ['offer_id' => $offer->offer_id]]);
        });

        $this->actingAs($this->admin())
            ->patchJson(route('admin.g2g.offers.update', $offer), $this->validPayload(['unit_price' => 39.99]))
            ->assertOk()
            ->assertJson(['status' => true, 'message' => 'Offer has been successfully updated and synced live on G2G Market.']);

        // Verify G2G was called
        $this->assertEquals(39.99, $offer->fresh()->unit_price);
    }

    /** Without attributes: saves locally, persists override, no G2G call. */
    public function test_without_attributes_saves_locally_and_persists_override(): void
    {
        $offer = $this->offerWithoutAttributes();

        // Do NOT mock G2GService - we expect no call to upsertOffer

        $response = $this->actingAs($this->admin())
            ->patchJson(route('admin.g2g.offers.update', $offer), $this->validPayload(['unit_price' => 39.99]))
            ->assertOk()
            ->assertJson([
                'status' => true,
                'message' => 'Saved locally. Attributes are missing, so this change is not live on G2G yet.',
                'local_only' => true,
            ]);

        // Local record updated
        $offer->refresh();
        $this->assertEquals(39.99, $offer->unit_price);
        $this->assertEquals(10, $offer->api_qty);

        // Override persisted
        $mapping = \App\Models\G2GProductMapping::where('g2g_offer_id', $offer->offer_id)->first();
        $localProductId = $mapping->product_id;

        $override = MarketplaceProductOverride::forMarketplace('g2g')
            ->where('product_id', $localProductId)
            ->first();

        $this->assertNotNull($override);
        $this->assertSame(39.99, (float) $override->manual_price);
        $this->assertSame('EUR', $override->manual_price_currency);
    }

    /** Without attributes but changing title/description: should fail (requires G2G push). */
    public function test_without_attributes_changing_push_required_fields_fails(): void
    {
        $offer = $this->offerWithoutAttributes();

        $payload = $this->validPayload([
            'unit_price'   => 39.99,
            'offer_title'  => 'Changed Title', // Changing title requires push
        ]);

        $response = $this->actingAs($this->admin())
            ->patchJson(route('admin.g2g.offers.update', $offer), $payload);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['offer_attributes_json']);
    }

    /** Title with trailing space or \r\n still counts as unchanged for local-only check. */
    public function test_trailing_space_in_title_counts_as_unchanged(): void
    {
        $offer = $this->offerWithoutAttributes();

        $payload = $this->validPayload([
            'unit_price' => 39.99,
            'offer_title' => 'Amazon 50 EUR ', // Trailing space — should be treated as unchanged
        ]);

        $response = $this->actingAs($this->admin())
            ->patchJson(route('admin.g2g.offers.update', $offer), $payload);

        // Should save locally because title is not really changed (just trailing whitespace)
        $response->assertOk()
            ->assertJson(['status' => true, 'local_only' => true]);
    }

    /** Territory change without attributes returns 422. */
    public function test_territory_change_without_attributes_returns_422(): void
    {
        $offer = $this->offerWithoutAttributes();

        $response = $this->actingAs($this->admin())
            ->patchJson(route('admin.g2g.offers.update', $offer), [
                'sales_territory_type' => 'by_country',
                'countries' => ['US'],
            ]);

        $response->assertStatus(422);
    }

    /** Wholesale change without attributes returns 422. */
    public function test_wholesale_change_without_attributes_returns_422(): void
    {
        $offer = $this->offerWithoutAttributes();

        $response = $this->actingAs($this->admin())
            ->patchJson(route('admin.g2g.offers.update', $offer), [
                'wholesale_min' => [5],
                'wholesale_max' => [10],
                'wholesale_price' => [15.00],
            ]);

        $response->assertStatus(422);
    }

    /** Empty offer_id returns 422 and writes nothing to the database. */
    public function test_empty_offer_id_rejected_and_writes_nothing(): void
    {
        $product = Product::create([
            'slug'                => 'amazon-50-eur',
            'name'                => 'Amazon 50 EUR',
            'face_value_amount'   => 50.00,
            'face_value_currency' => 'EUR',
        ]);

        $offer = G2GOffer::create([
            'offer_id'          => '',
            'product_id'        => 'g2g-product-abc',
            'service_id'        => 'g2g-service-abc',
            'brand_id'          => 'g2g-brand-abc',
            'offer_title'       => 'Amazon 50 EUR',
            'description'       => 'A fifty euro Amazon gift card, delivered instantly.',
            'unit_price'        => 45.00,
            'currency'          => 'EUR',
            'api_qty'           => 10,
            'min_qty'           => 1,
            'low_stock_alert_qty' => 2,
            'sales_territory_settings' => ['settings_type' => 'global', 'countries' => []],
            'offer_attributes'  => null,
        ]);

        \DB::table('g2g_product_mappings')->insert([
            'product_id'     => $product->id,
            'g2g_product_id' => 'g2g-product-abc',
            'g2g_offer_id'   => 'G2GOFFER-EMPTY-ID',
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        // No override should be created
        $beforeOverrideCount = MarketplaceProductOverride::forMarketplace('g2g')->count();

        $response = $this->actingAs($this->admin())
            ->patchJson(route('admin.g2g.offers.update', $offer), $this->validPayload(['unit_price' => 39.99]));

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['base']);

        // Verify nothing was written
        $afterOverrideCount = MarketplaceProductOverride::forMarketplace('g2g')->count();
        $this->assertSame($beforeOverrideCount, $afterOverrideCount);
    }

    /** Without attributes and no product mapping: returns clear error. */
    public function test_without_attributes_and_no_mapping_returns_error(): void
    {
        $offer = G2GOffer::create([
            'offer_id'          => 'G2GOFFER-NO-MAP',
            'product_id'        => 'g2g-product-xyz',
            'service_id'        => 'g2g-service-abc',
            'brand_id'          => 'g2g-brand-abc',
            'offer_title'       => 'Amazon 50 EUR',
            'description'       => 'A fifty euro Amazon gift card, delivered instantly.',
            'unit_price'        => 45.00,
            'currency'          => 'EUR',
            'api_qty'           => 10,
            'min_qty'           => 1,
            'low_stock_alert_qty' => 2,
            'sales_territory_settings' => ['settings_type' => 'global', 'countries' => []],
            'offer_attributes'  => null,
        ]);
        // No g2g_product_mappings row inserted

        $this->actingAs($this->admin())
            ->patchJson(route('admin.g2g.offers.update', $offer), $this->validPayload(['unit_price' => 39.99]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['base']);
    }

    /** The override survives a later sync (PricingEngine reads manual_price). */
    public function test_override_survives_later_sync(): void
    {
        $offer = $this->offerWithoutAttributes();

        // First save locally with new price
        $this->actingAs($this->admin())
            ->patchJson(route('admin.g2g.offers.update', $offer), $this->validPayload(['unit_price' => 39.99]))
            ->assertOk();

        $product = Product::where('slug', 'amazon-50-eur')->first();
        $override = MarketplaceProductOverride::forMarketplace('g2g')
            ->where('product_id', $product->id)
            ->first();

        // Now simulate PricingEngine pricing the product for G2G
        $pricing = app(\App\Services\Pricing\PricingEngine::class)->price($product, ['marketplace' => 'g2g']);

        // Should use the manual override price
        $this->assertSame(39.99, $pricing->listPrice);
        // Check that manual override note is present
        $this->assertTrue(count($pricing->notes) > 0);
        $this->assertStringContainsString('manual', strtolower(implode(' ', $pricing->notes)));
    }

    /** Offer WITH attributes but empty offer_id still pushes to G2G (creates new offer). */
    public function test_with_attributes_and_empty_offer_id_still_pushes_to_g2g(): void
    {
        $product = Product::create([
            'slug'                => 'amazon-50-eur-3',
            'name'                => 'Amazon 50 EUR 3',
            'face_value_amount'   => 50.00,
            'face_value_currency' => 'EUR',
        ]);

        $offer = G2GOffer::create([
            'offer_id'          => '', // Empty offer_id
            'product_id'        => 'g2g-product-abc',
            'service_id'        => 'g2g-service-abc',
            'brand_id'          => 'g2g-brand-abc',
            'offer_title'       => 'Amazon 50 EUR',
            'description'       => 'A fifty euro Amazon gift card, delivered instantly.',
            'unit_price'        => 45.00,
            'currency'          => 'EUR',
            'api_qty'           => 10,
            'min_qty'           => 1,
            'low_stock_alert_qty' => 2,
            'sales_territory_settings' => ['settings_type' => 'global', 'countries' => []],
            'offer_attributes'  => [['attribute_group_id' => 'real-group', 'attribute_id' => 'real-attribute']],
        ]);

        \DB::table('g2g_product_mappings')->insert([
            'product_id'     => $product->id,
            'g2g_product_id' => 'g2g-product-abc',
            'g2g_offer_id'   => 'G2GOFFER-NEW-CREATED',
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        $this->mock(G2GService::class, function (MockInterface $m) use ($offer) {
            $m->shouldReceive('upsertOffer')
                ->once()
                ->andReturn(['payload' => ['offer_id' => 'G2GOFFER-NEW-CREATED']]);
        });

        $response = $this->actingAs($this->admin())
            ->patchJson(route('admin.g2g.offers.update', $offer), $this->validPayload(['unit_price' => 39.99]));

        // Should succeed and push to G2G (not return 422 for empty offer_id)
        $response->assertOk()
            ->assertJson(['status' => true, 'message' => 'Offer has been successfully updated and synced live on G2G Market.']);
    }
}