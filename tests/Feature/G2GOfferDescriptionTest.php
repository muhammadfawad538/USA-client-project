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
 * The client asked for every G2G offer's description to carry the product's
 * own text, a "How to redeem" section, and a closing signature -- G2G only,
 * nothing else.
 *
 * Built as SyncProductToG2GJob::buildG2GOfferDescription(), called once per
 * push and threaded through unchanged into both the payload sent to G2G
 * (upsertOffer()'s 'description' key) and the local g2g_offers.description
 * column, so the two can never drift apart.
 */
class G2GOfferDescriptionTest extends TestCase
{
    use RefreshDatabase;

    private function product(array $o = []): Product
    {
        $product = Product::create([
            'slug'        => $o['slug'] ?? '1-800-flowers-75-usd',
            'name'        => $o['name'] ?? '1-800-Flowers 75 USD',
            'description' => array_key_exists('description', $o) ? $o['description'] : 'A generic 1-800-Flowers gift card.',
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

    /** @return array{0: array, 1: string} [$capturedPayload, $offerId] */
    private function runAndCapturePayload(Product $product, string $offerId = 'G1789666408322GU'): array
    {
        $capturedPayload = null;

        $this->mock(G2GService::class, function ($mock) use ($offerId, &$capturedPayload) {
            $mock->shouldReceive('productAttributes')
                ->andReturn(['payload' => ['attribute_group_list' => []]]);

            $mock->shouldReceive('upsertOffer')
                ->andReturnUsing(function (array $payload) use ($offerId, &$capturedPayload) {
                    $capturedPayload = $payload;

                    return ['payload' => ['offer_id' => $offerId]];
                });
        });

        dispatch_sync(new SyncProductToG2GJob($product));

        return [$capturedPayload, $offerId];
    }

    public function test_description_is_included_in_the_g2g_payload(): void
    {
        $product = $this->product();

        [$payload] = $this->runAndCapturePayload($product);

        $this->assertArrayHasKey('description', $payload);
        $this->assertNotSame('', $payload['description']);
    }

    public function test_existing_product_description_is_preserved(): void
    {
        $product = $this->product(['description' => 'Redeemable in-store and online at 1-800-Flowers.']);

        [$payload] = $this->runAndCapturePayload($product);

        $this->assertStringContainsString('Redeemable in-store and online at 1-800-Flowers.', $payload['description']);
    }

    public function test_redeem_section_and_signature_are_included(): void
    {
        $product = $this->product();

        [$payload] = $this->runAndCapturePayload($product);

        // The final, client-approved copy -- generic across gift cards, game
        // keys, top-ups and subscriptions, so nothing here names a product type.
        $this->assertStringContainsString('How to Redeem:', $payload['description']);
        $this->assertStringContainsString(
            'Visit the official platform or service associated with your purchased product.',
            $payload['description']
        );
        $this->assertStringContainsString(
            'Enter the provided code exactly as shown and follow the on-screen instructions.',
            $payload['description']
        );
        $this->assertStringContainsString('Important:', $payload['description']);
        $this->assertStringContainsString('Do not share your code with anyone.', $payload['description']);
        $this->assertStringContainsString(
            "cannot be transferred or reused.",
            $payload['description']
        );
        $this->assertStringContainsString(
            'Thank you for choosing us! We truly appreciate your business and hope you enjoy your purchase.',
            $payload['description']
        );
        $this->assertStringContainsString(
            'please feel free to contact us.',
            $payload['description']
        );

        // Still driven by config, not hardcoded in the job -- the requirement
        // that this stay changeable without touching SyncProductToG2GJob.
        $this->assertStringContainsString(
            trim((string) config('services.g2g.offer_redeem_instructions')),
            $payload['description']
        );
        $this->assertStringContainsString(
            trim((string) config('services.g2g.offer_signature')),
            $payload['description']
        );
    }

    /** A product with no description of its own must still get the redeem section and signature. */
    public function test_a_blank_product_description_still_gets_redeem_and_signature(): void
    {
        $product = $this->product(['description' => null]);

        [$payload] = $this->runAndCapturePayload($product);

        $this->assertStringContainsString('How to Redeem:', $payload['description']);
        $this->assertStringContainsString(
            trim((string) config('services.g2g.offer_signature')),
            $payload['description']
        );
    }

    public function test_g2g_offers_description_stores_the_same_generated_description(): void
    {
        $product = $this->product(['description' => 'Redeemable worldwide.']);

        [$payload, $offerId] = $this->runAndCapturePayload($product, 'G-description-store');

        $offer = G2GOffer::where('marketplace', 'g2g')->where('offer_id', $offerId)->first();

        $this->assertNotNull($offer);
        $this->assertSame($payload['description'], $offer->description);
    }

    /**
     * The point of building this description in SyncProductToG2GJob rather
     * than anywhere shared: Product::description itself, and every other
     * marketplace/supplier path that reads it, must be completely untouched.
     */
    public function test_the_products_own_description_column_is_never_modified(): void
    {
        $product = $this->product(['description' => 'Original supplier-sourced description.']);

        $this->runAndCapturePayload($product);

        $this->assertSame('Original supplier-sourced description.', $product->fresh()->description);
    }

    /** The final copy replaced the earlier placeholder text -- locked in so it cannot silently regress. */
    public function test_no_placeholder_text_remains_in_the_generated_description(): void
    {
        $product = $this->product();

        [$payload] = $this->runAndCapturePayload($product);

        $this->assertStringNotContainsString('PLACEHOLDER', $payload['description']);
    }
}
