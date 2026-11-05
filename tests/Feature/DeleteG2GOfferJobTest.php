<?php

namespace Tests\Feature;

use App\Jobs\DeleteG2GOfferJob;
use App\Models\G2GOffer;
use App\Models\G2GProductMapping;
use App\Models\Product;
use App\Services\G2GService;
use App\Services\Exceptions\G2GOfferNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeleteG2GOfferJobTest extends TestCase
{
    use RefreshDatabase;

    private function product(): Product
    {
        return Product::create([
            'slug' => 'test-product-' . uniqid(),
            'name' => 'Test Product',
            'category' => 'Gift Card',
            'brand_slug' => 'test-brand',
        ]);
    }

    private function offer(array $overrides = []): G2GOffer
    {
        $product = $this->product();
        return G2GOffer::create(array_merge([
            'marketplace'   => 'g2g',
            'offer_id'      => 'offer-123',
            'offer_title'   => 'Test Offer',
            'seller_id'     => 'seller-1',
            'product_id'    => $product->id,
            'service_id'    => 'svc-1',
            'brand_id'      => 'brand-1',
            'currency'      => 'USD',
            'unit_price'    => 10,
            'available_qty' => 5,
            'api_qty'       => 5,
        ], $overrides));
    }

    private function mapping(string $g2gOfferId = 'offer-123', ?int $productId = null): G2GProductMapping
    {
        if ($productId === null) {
            $product = $this->product();
            $productId = $product->id;
        }
        return G2GProductMapping::create([
            'product_id'      => $productId,
            'g2g_product_id'  => 'g2g-product-1',
            'g2g_offer_id'    => $g2gOfferId,
            'status'          => 'synced',
        ]);
    }

    public function test_404_removes_local_row_and_succeeds(): void
    {
        $offer = $this->offer();
        $this->mapping($offer->offer_id, $offer->product_id);

        $this->mock(G2GService::class, function ($mock) use ($offer) {
            $mock->shouldReceive('deleteOffer')
                ->with($offer->offer_id)
                ->once()
                ->andThrow(new G2GOfferNotFoundException($offer->offer_id));
        });

        $job = new DeleteG2GOfferJob($offer->id, $offer->offer_id);
        $job->handle(app(G2GService::class));

        $this->assertDatabaseMissing('marketplace_offers', ['id' => $offer->id]);
        $this->assertDatabaseMissing('g2g_product_mappings', ['g2g_offer_id' => $offer->offer_id]);
    }

    public function test_500_keeps_local_row_and_fails_job(): void
    {
        $offer = $this->offer();
        $this->mapping($offer->offer_id, $offer->product_id);

        $this->mock(G2GService::class, function ($mock) use ($offer) {
            $mock->shouldReceive('deleteOffer')
                ->with($offer->offer_id)
                ->once()
                ->andThrow(new \Exception('G2G Marketplace Connection Refused: Internal Server Error'));
        });

        $job = new DeleteG2GOfferJob($offer->id, $offer->offer_id);

        $this->expectException(\Exception::class);
        $job->handle(app(G2GService::class));

        $this->assertDatabaseHas('marketplace_offers', ['id' => $offer->id]);
        $this->assertDatabaseHas('g2g_product_mappings', ['g2g_offer_id' => $offer->offer_id]);
    }

    public function test_success_removes_local_row(): void
    {
        $offer = $this->offer();
        $this->mapping($offer->offer_id, $offer->product_id);

        $this->mock(G2GService::class, function ($mock) use ($offer) {
            $mock->shouldReceive('deleteOffer')
                ->with($offer->offer_id)
                ->once()
                ->andReturn(['payload' => ['success' => true]]);
        });

        $job = new DeleteG2GOfferJob($offer->id, $offer->offer_id);
        $job->handle(app(G2GService::class));

        $this->assertDatabaseMissing('marketplace_offers', ['id' => $offer->id]);
        $this->assertDatabaseMissing('g2g_product_mappings', ['g2g_offer_id' => $offer->offer_id]);
    }

    public function test_second_delete_of_already_removed_row_does_not_error(): void
    {
        // First delete succeeds
        $offer = $this->offer();
        $this->mapping($offer->offer_id, $offer->product_id);

        $this->mock(G2GService::class, function ($mock) use ($offer) {
            $mock->shouldReceive('deleteOffer')
                ->with($offer->offer_id)
                ->once()
                ->andReturn(['payload' => ['success' => true]]);
        });

        $job = new DeleteG2GOfferJob($offer->id, $offer->offer_id);
        $job->handle(app(G2GService::class));

        $this->assertDatabaseMissing('marketplace_offers', ['id' => $offer->id]);

        // Second delete - row already gone, G2G returns 404
        $offer2 = $this->offer(['offer_id' => 'offer-456']);
        $this->mapping('offer-456', $offer2->product_id);

        $this->mock(G2GService::class, function ($mock) use ($offer2) {
            $mock->shouldReceive('deleteOffer')
                ->with('offer-456')
                ->once()
                ->andThrow(new G2GOfferNotFoundException('offer-456'));
        });

        $job2 = new DeleteG2GOfferJob($offer2->id, 'offer-456');
        $job2->handle(app(G2GService::class));

        $this->assertDatabaseMissing('marketplace_offers', ['id' => $offer2->id]);
    }
}