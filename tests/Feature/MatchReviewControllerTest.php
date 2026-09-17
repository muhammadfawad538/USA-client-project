<?php

namespace Tests\Feature;

use App\Jobs\SyncProductToG2GJob;
use App\Models\MarketplaceMatchReview;
use App\Models\G2GProduct;
use App\Models\MarketplaceProductOverride;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * The admin screen where products the matcher refused to guess at get mapped by
 * hand — plan Phase 2a Step 1.
 */
class MatchReviewControllerTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::create([
            'name'     => 'Admin',
            'email'    => 'admin@example.test',
            'password' => bcrypt('secret'),
        ]);

        // 'role' is not in the model's Fillable attribute, so mass assignment drops
        // it and the column defaults to 'user' — which AdminMiddleware rejects.
        $this->admin->forceFill(['role' => 'admin'])->save();

        $this->product = Product::create([
            'slug' => 'aircash-10-eur-at',
            'name' => 'Aircash 10 EUR AT',
        ]);

        // service_id and brand_id are NOT NULL on this table.
        G2GProduct::create([
            'product_id'   => 'g2g-amazon-uk',
            'product_name' => 'Gift Cards > Amazon > UK',
            'service_id'   => 'svc-giftcards',
            'brand_id'     => 'brand-amazon',
        ]);

        MarketplaceMatchReview::create([
            'product_id'      => $this->product->id,
            'product_name'    => $this->product->name,
            'parsed_brand'    => 'aircash',
            'parsed_region'   => 'AT',
            'best_score'      => 0.0,
            'candidate_count' => 10,
            'reason'          => 'No candidate matched brand "aircash" in region AT.',
            'status'          => MarketplaceMatchReview::STATUS_PENDING,
        ]);
    }

    private function url(string $path = ''): string
    {
        return '/'.config('admin.prefix').'/match-reviews'.$path;
    }

    public function test_queue_lists_pending_products_with_the_reason(): void
    {
        $this->actingAs($this->admin)
            ->get($this->url())
            ->assertOk()
            ->assertSee('Aircash 10 EUR AT')
            ->assertSee('No candidate matched brand', false);
    }

    public function test_queue_requires_authentication(): void
    {
        $this->get($this->url())->assertRedirect();
    }

    public function test_candidates_endpoint_filters_by_search_term(): void
    {
        $this->actingAs($this->admin)
            ->getJson($this->url('/candidates?q=Amazon'))
            ->assertOk()
            ->assertJsonPath('data.0.product_id', 'g2g-amazon-uk');

        $this->actingAs($this->admin)
            ->getJson($this->url('/candidates?q=NoSuchBrand'))
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_saving_an_override_records_it_and_resolves_the_review(): void
    {
        $this->actingAs($this->admin)
            ->postJson($this->url('/override'), [
                'product_id'       => $this->product->id,
                'g2g_product_id'   => 'g2g-amazon-uk',
                'g2g_product_name' => 'Gift Cards > Amazon > UK',
                'note'             => 'verified by hand',
            ])
            ->assertOk()
            ->assertJsonPath('status', true);

        $this->assertDatabaseHas('marketplace_product_overrides', [
            'product_id'     => $this->product->id,
            'g2g_product_id' => 'g2g-amazon-uk',
            'created_by'     => $this->admin->email,
            'note'           => 'verified by hand',
        ]);

        $this->assertSame(
            MarketplaceMatchReview::STATUS_RESOLVED,
            MarketplaceMatchReview::where('product_id', $this->product->id)->value('status')
        );
    }

    /** Re-mapping the same product must update the pin, not create a second one. */
    public function test_saving_twice_updates_rather_than_duplicates(): void
    {
        $payload = [
            'product_id'     => $this->product->id,
            'g2g_product_id' => 'g2g-amazon-uk',
        ];

        $this->actingAs($this->admin)->postJson($this->url('/override'), $payload)->assertOk();

        $this->actingAs($this->admin)
            ->postJson($this->url('/override'), array_merge($payload, ['g2g_product_id' => 'g2g-other']))
            ->assertOk();

        $this->assertSame(1, MarketplaceProductOverride::where('product_id', $this->product->id)->count());
        $this->assertSame(
            'g2g-other',
            MarketplaceProductOverride::where('product_id', $this->product->id)->value('g2g_product_id')
        );
    }

    public function test_removing_an_override_returns_the_product_to_the_queue(): void
    {
        $this->actingAs($this->admin)->postJson($this->url('/override'), [
            'product_id'     => $this->product->id,
            'g2g_product_id' => 'g2g-amazon-uk',
        ])->assertOk();

        $this->actingAs($this->admin)
            ->postJson($this->url('/override/remove'), ['product_id' => $this->product->id])
            ->assertOk();

        $this->assertDatabaseMissing('marketplace_product_overrides', ['product_id' => $this->product->id]);

        $this->assertSame(
            MarketplaceMatchReview::STATUS_PENDING,
            MarketplaceMatchReview::where('product_id', $this->product->id)->value('status')
        );
    }

    /** A saved mapping must not need a separate manual sync step to go live. */
    public function test_saving_an_override_dispatches_the_sync_job(): void
    {
        Queue::fake();

        $this->actingAs($this->admin)
            ->postJson($this->url('/override'), [
                'product_id'     => $this->product->id,
                'g2g_product_id' => 'g2g-amazon-uk',
            ])
            ->assertOk();

        Queue::assertPushed(SyncProductToG2GJob::class, 1);
    }

    /** A validation failure must not queue a sync for a mapping that was never saved. */
    public function test_a_failed_mapping_request_does_not_dispatch_a_sync(): void
    {
        Queue::fake();

        $this->actingAs($this->admin)
            ->postJson($this->url('/override'), [
                'product_id' => 999999,
                'g2g_product_id' => 'g2g-amazon-uk',
            ])
            ->assertStatus(422);

        Queue::assertNothingPushed();
    }

    /** Saving the same mapping twice in quick succession queues one sync, not two. */
    public function test_saving_the_same_mapping_twice_does_not_double_dispatch(): void
    {
        Queue::fake();

        $payload = [
            'product_id'     => $this->product->id,
            'g2g_product_id' => 'g2g-amazon-uk',
        ];

        $this->actingAs($this->admin)->postJson($this->url('/override'), $payload)->assertOk();
        $this->actingAs($this->admin)->postJson($this->url('/override'), $payload)->assertOk();

        Queue::assertPushed(SyncProductToG2GJob::class, 1);
    }

    public function test_override_rejects_an_unknown_product(): void
    {
        $this->actingAs($this->admin)
            ->postJson($this->url('/override'), [
                'product_id'     => 999999,
                'g2g_product_id' => 'g2g-amazon-uk',
            ])
            ->assertStatus(422);
    }

    public function test_status_filter_separates_pending_from_resolved(): void
    {
        $this->actingAs($this->admin)->postJson($this->url('/override'), [
            'product_id'     => $this->product->id,
            'g2g_product_id' => 'g2g-amazon-uk',
        ])->assertOk();

        // Now resolved, so it should not appear under the pending filter.
        $this->actingAs($this->admin)
            ->get($this->url('?status=pending'))
            ->assertOk()
            ->assertDontSee('Aircash 10 EUR AT');

        $this->actingAs($this->admin)
            ->get($this->url('?status=resolved'))
            ->assertOk()
            ->assertSee('Aircash 10 EUR AT');
    }
}
