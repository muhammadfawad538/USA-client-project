<?php

namespace Tests\Feature;

use App\Jobs\SyncProductToG2GJob;
use App\Models\G2GOffer;
use App\Models\G2GProductMapping;
use App\Models\MarketplaceListing;
use App\Models\MarketplaceOrder;
use App\Models\MarketplaceProductOverride;
use App\Models\Product;
use App\Models\Settings;
use App\Models\SupplierProductOffer;
use App\Models\User;
use App\Services\G2GService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Tests for G2GOfferController@fetchAttributes:
 * - Fetches attributes from G2G and saves to offer_attributes (local only)
 * - Never calls upsertOffer
 * - Respects locked attributes
 * - Does not overwrite existing attributes unless force=true
 * - Rate limited to one fetch per minute per offer
 * - Returns Match Reviews link on AttributeUnresolvedException
 * - Does not update G2GProductMapping
 */
class G2GOfferFetchAttributesTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->admin());
    }

    private function setupProductAndOffer(): array
    {
        $product = Product::create([
            'slug' => 'test-product',
            'name' => 'Test Product 100 USD',
            'store_category' => 'gift_card',
            'face_value_amount' => 100,
            'face_value_currency' => 'USD',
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

        // Create mapping with both g2g_offer_id and g2g_product_id
        // Controller looks up by g2g_offer_id first, then g2g_product_id
        $mapping = G2GProductMapping::create([
            'product_id'       => $product->id,
            'g2g_product_id'   => '28cae7ea-6158-4915-adc5-36283894af9e',
            'g2g_offer_id'     => 'G1789666408322GU',
        ]);

        $offer = G2GOffer::create([
            'marketplace'            => MarketplaceOrder::MARKETPLACE_G2G,
            'offer_id'               => 'G1789666408322GU',
            'product_id'             => '28cae7ea-6158-4915-adc5-36283894af9e',
            'service_id'             => 'svc-giftcards',
            'brand_id'               => 'brand-test',
            'offer_title'            => 'Test Offer',
            'description'            => 'Test description for offer',
            'currency'               => 'USD',
            'unit_price'             => 95.00,
            'available_qty'          => 10,
            'api_qty'                => 10,
            'min_qty'                => 1,
            'low_stock_alert_qty'    => 2,
            'sales_territory_settings' => ['settings_type' => 'global', 'countries' => []],
            'offer_attributes'       => [],
        ]);

        return [$product, $mapping, $offer];
    }

    private function fakeG2GService(array $attributesPayload): void
    {
        $this->mock(G2GService::class, function ($mock) use ($attributesPayload) {
            $mock->shouldReceive('productAttributes')
                ->andReturn(['payload' => $attributesPayload]);
            // Ensure upsertOffer is NEVER called in any test
            $mock->shouldNotReceive('upsertOffer');
        });
    }

    public function test_fetch_attributes_saves_to_offer_and_returns_success(): void
    {
        [$product, $mapping, $offer] = $this->setupProductAndOffer();

        $attributesPayload = [
            'attribute_group_list' => [
                [
                    'attribute_group_id' => 'grp-1',
                    'attribute_group_name' => 'Denomination',
                    'attribute_list' => [
                        ['attribute_id' => 'attr-1', 'attribute_name' => '100 USD'],
                        ['attribute_id' => 'attr-2', 'attribute_name' => '50 USD'],
                    ],
                ],
            ],
        ];

        $this->fakeG2GService($attributesPayload);

        $response = $this->post(route('admin.g2g.offers.fetch-attributes', $offer->id));

        $response->assertStatus(200)
            ->assertJson([
                'status' => true,
                'message' => 'Attributes fetched. Not yet pushed to G2G.',
            ]);

        // Verify offer_attributes was updated
        $offer->refresh();
        $this->assertNotEmpty($offer->offer_attributes);
        $this->assertArrayHasKey('attribute_group_id', $offer->offer_attributes[0]);
    }

    public function test_fetch_attributes_does_not_call_upsert_offer(): void
    {
        [$product, $mapping, $offer] = $this->setupProductAndOffer();

        $attributesPayload = [
            'attribute_group_list' => [
                [
                    'attribute_group_id' => 'grp-1',
                    'attribute_group_name' => 'Denomination',
                    'attribute_list' => [
                        ['attribute_id' => 'attr-1', 'attribute_name' => '100 USD'],
                    ],
                ],
            ],
        ];

        $this->fakeG2GService($attributesPayload);

        $this->post(route('admin.g2g.offers.fetch-attributes', $offer->id));

        // The mock already has shouldNotReceive('upsertOffer') in fakeG2GService()
    }

    public function test_fetch_attributes_with_locked_override_respects_lock(): void
    {
        [$product, $mapping, $offer] = $this->setupProductAndOffer();

        MarketplaceProductOverride::create([
            'marketplace'       => MarketplaceOrder::MARKETPLACE_G2G,
            'product_id'        => $product->id,
            'g2g_product_id'    => $mapping->g2g_product_id,
            'locked_value'      => 100,  // numeric value only
            'locked_value_currency' => 'USD',
        ]);

        $attributesPayload = [
            'attribute_group_list' => [
                [
                    'attribute_group_id' => 'grp-1',
                    'attribute_group_name' => 'Denomination',
                    'attribute_list' => [
                        ['attribute_id' => 'attr-1', 'attribute_name' => '100 USD'],
                        ['attribute_id' => 'attr-2', 'attribute_name' => '50 USD'],
                    ],
                ],
            ],
        ];

        $this->fakeG2GService($attributesPayload);

        $response = $this->post(route('admin.g2g.offers.fetch-attributes', $offer->id));

        $response->assertStatus(200);
        $offer->refresh();
        // Resolved attributes contain attribute_group_id and attribute_id
        $this->assertEquals('attr-1', $offer->offer_attributes[0]['attribute_id']);
    }

    public function test_existing_attributes_are_not_overwritten_without_force(): void
    {
        [$product, $mapping, $offer] = $this->setupProductAndOffer();

        // Set existing attributes
        $offer->update(['offer_attributes' => [
            ['attribute_group_id' => 'grp-old', 'attribute_id' => 'attr-old', 'attribute_name' => 'Old Value'],
        ]]);

        $attributesPayload = [
            'attribute_group_list' => [
                [
                    'attribute_group_id' => 'grp-new',
                    'attribute_group_name' => 'Denomination',
                    'attribute_list' => [
                        ['attribute_id' => 'attr-new', 'attribute_name' => 'New Value'],
                    ],
                ],
            ],
        ];

        $this->fakeG2GService($attributesPayload);

        $response = $this->post(route('admin.g2g.offers.fetch-attributes', $offer->id));

        $response->assertStatus(422)
            ->assertJson([
                'status' => false,
                'message' => 'This offer already has attributes. Resend with force=true to overwrite them.',
            ]);

        // Verify original attributes preserved
        $offer->refresh();
        $this->assertEquals('attr-old', $offer->offer_attributes[0]['attribute_id']);
    }

    public function test_existing_attributes_can_be_overwritten_with_force_flag(): void
    {
        [$product, $mapping, $offer] = $this->setupProductAndOffer();

        // Set existing attributes
        $offer->update(['offer_attributes' => [
            ['attribute_group_id' => 'grp-old', 'attribute_id' => 'attr-old', 'attribute_name' => 'Old Value'],
        ]]);

        $attributesPayload = [
            'attribute_group_list' => [
                [
                    'attribute_group_id' => 'grp-new',
                    'attribute_group_name' => 'Denomination',
                    'attribute_list' => [
                        ['attribute_id' => 'attr-new', 'attribute_name' => 'New Value'],
                    ],
                ],
            ],
        ];

        $this->fakeG2GService($attributesPayload);

        $response = $this->post(route('admin.g2g.offers.fetch-attributes', $offer->id), [
            'force' => true,
        ]);

        $response->assertStatus(200);
        $offer->refresh();
        $this->assertEquals('attr-new', $offer->offer_attributes[0]['attribute_id']);
    }

    public function test_fetch_attributes_rate_limited_to_one_per_minute(): void
    {
        [$product, $mapping, $offer] = $this->setupProductAndOffer();

        $attributesPayload = [
            'attribute_group_list' => [
                [
                    'attribute_group_id' => 'grp-1',
                    'attribute_group_name' => 'Denomination',
                    'attribute_list' => [
                        ['attribute_id' => 'attr-1', 'attribute_name' => '100 USD'],
                    ],
                ],
            ],
        ];

        $this->fakeG2GService($attributesPayload);

        // First request - allowed
        $response1 = $this->post(route('admin.g2g.offers.fetch-attributes', $offer->id));
        $response1->assertStatus(200);

        // Second request within cooldown - 429
        // Create fresh mock for second call (or allow multiple)
        $this->mock(G2GService::class, function ($mock) use ($attributesPayload) {
            $mock->shouldReceive('productAttributes')
                ->andReturn(['payload' => $attributesPayload]);
            $mock->shouldNotReceive('upsertOffer');
        });

        $response2 = $this->post(route('admin.g2g.offers.fetch-attributes', $offer->id));
        $response2->assertStatus(429)
            ->assertJson([
                'status' => false,
                'message' => 'Please wait a minute before fetching attributes for this offer again.',
            ]);
    }

    public function test_fetch_attributes_returns_match_reviews_link_on_unresolved(): void
    {
        // Create a product with NO clear numeric/currency signals
        $product = Product::create([
            'slug' => 'ambiguous-product',
            'name' => 'Ambiguous Product',  // no numbers or currency codes
            'store_category' => 'gift_card',
            'face_value_amount' => null,
            'face_value_currency' => null,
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

        $mapping = G2GProductMapping::create([
            'product_id'       => $product->id,
            'g2g_product_id'   => '28cae7ea-6158-4915-adc5-36283894af9e',
            'g2g_offer_id'     => 'G1789666408322GU',
        ]);

        $offer = G2GOffer::create([
            'marketplace'            => MarketplaceOrder::MARKETPLACE_G2G,
            'offer_id'               => 'G1789666408322GU',
            'product_id'             => '28cae7ea-6158-4915-adc5-36283894af9e',
            'service_id'             => 'svc-giftcards',
            'brand_id'               => 'brand-test',
            'offer_title'            => 'Test Offer',
            'description'            => 'Test description for offer',
            'currency'               => 'USD',
            'unit_price'             => 95.00,
            'available_qty'          => 10,
            'api_qty'                => 10,
            'min_qty'                => 1,
            'low_stock_alert_qty'    => 2,
            'sales_territory_settings' => ['settings_type' => 'global', 'countries' => []],
            'offer_attributes'       => [],
        ]);

        // No override, ambiguous attributes -> will throw AttributeUnresolvedException
        // Product has no numeric/currency signals, both options score 0
        $attributesPayload = [
            'attribute_group_list' => [
                [
                    'attribute_group_id' => 'grp-1',
                    'attribute_group_name' => 'Denomination',
                    'attribute_list' => [
                        ['attribute_id' => 'attr-1', 'attribute_name' => 'Option A'],
                        ['attribute_id' => 'attr-2', 'attribute_name' => 'Option B'],
                    ],
                ],
            ],
        ];

        $this->fakeG2GService($attributesPayload);

        $response = $this->post(route('admin.g2g.offers.fetch-attributes', $offer->id));

        $response->assertStatus(422);
        $json = $response->json();
        $this->assertFalse($json['status']);
        $this->assertStringContainsString('Match Reviews', $json['message']);
        $this->assertStringContainsString(route('admin.match.reviews.index'), $json['message']);
    }

    public function test_fetch_attributes_returns_422_when_no_mapping(): void
    {
        $product = Product::create([
            'slug' => 'no-mapping-product',
            'name' => 'No Mapping Product',
        ]);

        $offer = G2GOffer::create([
            'marketplace'            => MarketplaceOrder::MARKETPLACE_G2G,
            'offer_id'               => 'G-NOMAPPING',
            'product_id'             => 'non-existent-g2g-id',
            'service_id'             => 'svc-giftcards',
            'brand_id'               => 'brand-test',
            'offer_title'            => 'No Mapping Offer',
            'description'            => 'Test',
            'currency'               => 'USD',
            'unit_price'             => 10.00,
            'available_qty'          => 1,
            'api_qty'                => 1,
            'min_qty'                => 1,
            'low_stock_alert_qty'    => 1,
            'sales_territory_settings' => ['settings_type' => 'global', 'countries' => []],
            'offer_attributes'       => [],
        ]);

        $response = $this->post(route('admin.g2g.offers.fetch-attributes', $offer->id));

        $response->assertStatus(422)
            ->assertJson([
                'status' => false,
                'message' => 'No G2G product mapping found for this offer. Run product sync first.',
            ]);
    }

    public function test_fetch_attributes_does_not_update_g2g_product_mapping(): void
    {
        [$product, $mapping, $offer] = $this->setupProductAndOffer();

        // Mapping starts with null attribute fields
        $this->assertNull($mapping->attribute_group_id);
        $this->assertNull($mapping->attribute_id);

        $attributesPayload = [
            'attribute_group_list' => [
                [
                    'attribute_group_id' => 'grp-1',
                    'attribute_group_name' => 'Denomination',
                    'attribute_list' => [
                        ['attribute_id' => 'attr-1', 'attribute_name' => '100 USD'],
                    ],
                ],
            ],
        ];

        $this->fakeG2GService($attributesPayload);

        $this->post(route('admin.g2g.offers.fetch-attributes', $offer->id));

        // Mapping should NOT be updated by fetch
        $mapping->refresh();
        $this->assertNull($mapping->attribute_group_id, 'Fetch should not update G2GProductMapping.attribute_group_id');
        $this->assertNull($mapping->attribute_id, 'Fetch should not update G2GProductMapping.attribute_id');

        // But offer should have attributes
        $offer->refresh();
        $this->assertNotEmpty($offer->offer_attributes);
    }

    public function test_sync_product_to_g2g_job_still_updates_mapping_by_default(): void
    {
        [$product, $mapping, $offer] = $this->setupProductAndOffer();

        $this->assertNull($mapping->attribute_group_id);
        $this->assertNull($mapping->attribute_id);

        // Use the job directly with default updateMapping = true
        $job = new SyncProductToG2GJob($product);

        // Mock G2GService for the job's pushG2GOffer call
        $this->mock(G2GService::class, function ($mock) {
            $mock->shouldReceive('productAttributes')
                ->andReturn([
                    'payload' => [
                        'attribute_group_list' => [
                            [
                                'attribute_group_id' => 'grp-job',
                                'attribute_group_name' => 'Denomination',
                                'attribute_list' => [
                                    ['attribute_id' => 'attr-job', 'attribute_name' => '100 USD'],
                                ],
                            ],
                        ],
                    ],
                ]);
            $mock->shouldReceive('upsertOffer')
                ->andReturn(['payload' => ['offer_id' => 'G-FROM-JOB']]);
        });

        // Call the public resolveAttributesForFetch with updateMapping = true (default)
        $attrs = $job->resolveAttributesForFetch(
            ['payload' => [
                'attribute_group_list' => [
                    [
                        'attribute_group_id' => 'grp-job',
                        'attribute_group_name' => 'Denomination',
                        'attribute_list' => [
                            ['attribute_id' => 'attr-job', 'attribute_name' => '100 USD'],
                        ],
                    ],
                ],
            ]],
            $mapping->g2g_product_id,
            $product,
            null,
            true // updateMapping = true
        );

        // Need to call the internal method with updateMapping = true to test
        // The test above actually tests the public method; let's call internal via reflection
        $reflection = new \ReflectionMethod($job, 'buildAndStoreOfferAttributes');
        $reflection->setAccessible(true);
        $reflection->invoke($job,
            ['payload' => [
                'attribute_group_list' => [
                    [
                        'attribute_group_id' => 'grp-job2',
                        'attribute_group_name' => 'Denomination',
                        'attribute_list' => [
                            ['attribute_id' => 'attr-job2', 'attribute_name' => '100 USD'],
                        ],
                    ],
                ],
            ]],
            $mapping->g2g_product_id,
            $product,
            null,
            true // updateMapping = true
        );

        $mapping->refresh();
        $this->assertEquals('grp-job2', $mapping->attribute_group_id);
        $this->assertEquals('attr-job2', $mapping->attribute_id);
    }

    public function test_cooldown_not_set_on_validation_refusal(): void
    {
        [$product, $mapping, $offer] = $this->setupProductAndOffer();

        // Set existing attributes to trigger 422
        $offer->update(['offer_attributes' => [
            ['attribute_group_id' => 'grp-old', 'attribute_id' => 'attr-old', 'attribute_name' => 'Old Value'],
        ]]);

        $attributesPayload = [
            'attribute_group_list' => [
                [
                    'attribute_group_id' => 'grp-new',
                    'attribute_group_name' => 'Denomination',
                    'attribute_list' => [
                        ['attribute_id' => 'attr-new', 'attribute_name' => 'New Value'],
                    ],
                ],
            ],
        ];

        $this->fakeG2GService($attributesPayload);

        // First request - 422 due to existing attributes, cooldown should NOT be set
        $response1 = $this->post(route('admin.g2g.offers.fetch-attributes', $offer->id));
        $response1->assertStatus(422);

        // Second request - should be allowed (no cooldown)
        $response2 = $this->post(route('admin.g2g.offers.fetch-attributes', $offer->id), ['force' => true]);
        $response2->assertStatus(200);
    }

    public function test_cooldown_not_set_on_no_mapping(): void
    {
        $product = Product::create([
            'slug' => 'no-mapping-product',
            'name' => 'No Mapping Product 100 USD',
            'store_category' => 'gift_card',
            'face_value_amount' => 100,
            'face_value_currency' => 'USD',
        ]);

        $offer = G2GOffer::create([
            'marketplace'            => MarketplaceOrder::MARKETPLACE_G2G,
            'offer_id'               => 'G-NOMAPPING',
            'product_id'             => '28cae7ea-6158-4915-adc5-36283894af9e',  // matches mapping's g2g_product_id
            'service_id'             => 'svc-giftcards',
            'brand_id'               => 'brand-test',
            'offer_title'            => 'No Mapping Offer',
            'description'            => 'Test',
            'currency'               => 'USD',
            'unit_price'             => 10.00,
            'available_qty'          => 1,
            'api_qty'                => 1,
            'min_qty'                => 1,
            'low_stock_alert_qty'    => 1,
            'sales_territory_settings' => ['settings_type' => 'global', 'countries' => []],
            'offer_attributes'       => [],
        ]);

        // First request - 422 due to no mapping
        $response1 = $this->post(route('admin.g2g.offers.fetch-attributes', $offer->id));
        $response1->assertStatus(422);

        // Create mapping now with matching g2g_product_id
        $mapping = G2GProductMapping::create([
            'product_id'     => $product->id,
            'g2g_product_id' => '28cae7ea-6158-4915-adc5-36283894af9e',
            'g2g_offer_id'   => 'G-NOMAPPING',
        ]);

        $attributesPayload = [
            'attribute_group_list' => [
                [
                    'attribute_group_id' => 'grp-1',
                    'attribute_group_name' => 'Denomination',
                    'attribute_list' => [
                        ['attribute_id' => 'attr-1', 'attribute_name' => '100 USD'],
                    ],
                ],
            ],
        ];

        $this->fakeG2GService($attributesPayload);

        // Second request - should be allowed (no cooldown from first)
        $response2 = $this->post(route('admin.g2g.offers.fetch-attributes', $offer->id));
        \Log::info('Response 2 status: ' . $response2->status());
        \Log::info('Response 2 json: ' . json_encode($response2->json()));
        $response2->assertStatus(200);
    }
}