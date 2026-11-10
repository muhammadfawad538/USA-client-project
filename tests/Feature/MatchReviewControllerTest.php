<?php

namespace Tests\Feature;

use App\Jobs\SyncProductToG2AJob;
use App\Jobs\SyncProductToG2GJob;
use App\Models\MarketplaceMatchReview;
use App\Models\G2AProduct;
use App\Models\G2GProduct;
use App\Models\MarketplaceProductOverride;
use App\Models\Product;
use App\Models\SupplierProductOffer;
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

    private function offer(Product $product, string $supplierKey): SupplierProductOffer
    {
        return SupplierProductOffer::create([
            'product_id'      => $product->id,
            'supplier_key'    => $supplierKey,
            'supplier_sku'    => $supplierKey.'-sku-'.$product->id,
            'cost_price'      => 5.00,
            'currency'        => 'USD',
            'stock_available' => true,
            'stock_quantity'  => 10,
            'is_paused'       => false,
        ]);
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

    /**
     * The lead's own 10 Nov ask: "the product search in match reviews so Zak
     * can map against the full G2A catalogue". Before this, there was no way
     * to search G2A's catalogue from Match Review at all.
     */
    public function test_g2a_candidates_endpoint_filters_by_search_term(): void
    {
        G2AProduct::create(['product_id' => 'g2a-amazon-uk', 'name' => 'Amazon Gift Card UK']);
        G2AProduct::create(['product_id' => 'g2a-steam-us', 'name' => 'Steam Wallet US']);

        $this->actingAs($this->admin)
            ->getJson($this->url('/g2a-candidates?q=Amazon'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.product_id', 'g2a-amazon-uk')
            ->assertJsonPath('data.0.product_name', 'Amazon Gift Card UK');

        $this->actingAs($this->admin)
            ->getJson($this->url('/g2a-candidates?q=NoSuchBrand'))
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    /** A G2A candidate's catalogue is never searched by the G2G endpoint, and the reverse. */
    public function test_g2a_and_g2g_candidate_searches_do_not_see_each_others_catalogue(): void
    {
        G2AProduct::create(['product_id' => 'g2a-amazon-uk', 'name' => 'Amazon Gift Card UK']);

        $this->actingAs($this->admin)
            ->getJson($this->url('/candidates?q=Amazon'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.product_id', 'g2g-amazon-uk');
    }

    /** Picking a real G2A candidate pins an exact id, the same as a G2G pin does. */
    public function test_a_g2a_candidate_can_be_picked_and_saved_as_a_pinned_mapping(): void
    {
        G2AProduct::create(['product_id' => 'g2a-amazon-uk', 'name' => 'Amazon Gift Card UK']);

        Queue::fake();

        $this->actingAs($this->admin)
            ->postJson($this->url('/override'), [
                'marketplace'      => 'g2a',
                'product_id'       => $this->product->id,
                'g2g_product_id'   => 'g2a-amazon-uk',
                'g2g_product_name' => 'Amazon Gift Card UK',
            ])
            ->assertOk()
            ->assertJsonPath('status', true);

        $override = MarketplaceProductOverride::where('marketplace', 'g2a')
            ->where('product_id', $this->product->id)
            ->sole();

        $this->assertSame('g2a-amazon-uk', $override->g2g_product_id);
        $this->assertSame(MarketplaceProductOverride::METHOD_PRODUCT_ID, $override->match_method);

        Queue::assertPushed(SyncProductToG2AJob::class);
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

    /**
     * The client's own ask: a manual price for one marketplace, that never
     * leaks into another marketplace's price for the same product. Covers
     * G2A here, which (unlike G2G's own offer-edit screen) has no other
     * place to set one at all.
     */
    public function test_a_manual_price_can_be_saved_scoped_to_one_marketplace(): void
    {
        $this->actingAs($this->admin)->postJson($this->url('/override'), [
            'product_id'            => $this->product->id,
            'marketplace'           => 'g2a',
            'g2g_product_id'        => 'g2g-amazon-uk',
            'manual_price'          => 19.99,
            'manual_price_currency' => 'eur',
        ])->assertOk();

        $override = MarketplaceProductOverride::forMarketplace('g2a')
            ->where('product_id', $this->product->id)
            ->first();

        $this->assertNotNull($override);
        $this->assertSame(19.99, (float) $override->manual_price);
        $this->assertSame('EUR', $override->manual_price_currency);

        // Never written against G2G, which this request never named.
        $this->assertDatabaseMissing('marketplace_product_overrides', [
            'marketplace' => 'g2g',
            'product_id'  => $this->product->id,
            'manual_price' => 19.99,
        ]);
    }

    /**
     * A manual price alone, with no matching info at all, must be a
     * complete, valid save -- the client's own ask: a G2A price should not
     * require also pinning a G2G match that has nothing to do with it.
     */
    public function test_a_manual_price_alone_is_a_valid_save_with_no_matching_info(): void
    {
        $this->actingAs($this->admin)->postJson($this->url('/override'), [
            'product_id'            => $this->product->id,
            'marketplace'           => 'g2a',
            'manual_price'          => 19.99,
            'manual_price_currency' => 'eur',
        ])->assertOk();

        $override = MarketplaceProductOverride::forMarketplace('g2a')
            ->where('product_id', $this->product->id)
            ->first();

        $this->assertNotNull($override);
        $this->assertSame(19.99, (float) $override->manual_price);
        $this->assertNull($override->g2g_product_id);
        $this->assertNull($override->search_term);
    }

    /**
     * A price-only save must not falsely resolve the review -- the product
     * genuinely still has no G2G/G2A match, and marking it resolved would
     * hide that from the queue.
     */
    public function test_a_price_only_save_does_not_resolve_the_review(): void
    {
        $this->actingAs($this->admin)->postJson($this->url('/override'), [
            'product_id'            => $this->product->id,
            'marketplace'           => 'g2g',
            'manual_price'          => 19.99,
            'manual_price_currency' => 'eur',
        ])->assertOk();

        $this->assertSame(
            MarketplaceMatchReview::STATUS_PENDING,
            MarketplaceMatchReview::where('product_id', $this->product->id)->value('status')
        );
    }

    /** Neither a match nor a price is nothing to save at all. */
    public function test_saving_with_neither_matching_info_nor_a_price_is_refused(): void
    {
        $this->actingAs($this->admin)
            ->postJson($this->url('/override'), ['product_id' => $this->product->id])
            ->assertStatus(422);

        $this->assertDatabaseMissing('marketplace_product_overrides', ['product_id' => $this->product->id]);
    }

    /**
     * A price-only save on a product that was already matched must not
     * clear that match -- only the fields actually submitted should change.
     */
    public function test_a_later_price_only_save_does_not_clear_an_existing_match(): void
    {
        $this->actingAs($this->admin)->postJson($this->url('/override'), [
            'product_id'     => $this->product->id,
            'g2g_product_id' => 'g2g-amazon-uk',
        ])->assertOk();

        $this->actingAs($this->admin)->postJson($this->url('/override'), [
            'product_id'            => $this->product->id,
            'manual_price'          => 25.00,
            'manual_price_currency' => 'eur',
        ])->assertOk();

        $override = MarketplaceProductOverride::forMarketplace('g2g')
            ->where('product_id', $this->product->id)
            ->first();

        $this->assertSame('g2g-amazon-uk', $override->g2g_product_id);
        $this->assertSame(25.00, (float) $override->manual_price);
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

    // ------------------------------------------------ manual G2G product URL/ID
    //
    // OBSOLETE (2 of the original 4) -- these covered the retired "Manual G2G
    // Product" paste-a-URL field successfully extracting an id from a URL
    // (see MatchReviewController::extractG2GProductId()'s own commented-out
    // branch, and the Blade view's comment). That extraction no longer
    // happens, so these two no longer hold. Commented out rather than
    // deleted, in case brand coverage ever regresses and this is needed
    // again. The other two original tests in this group
    // (test_a_url_ending_in_a_generic_path_segment_is_refused,
    // test_an_unparseable_manual_value_is_refused_with_a_message) still pass
    // unchanged -- a URL is still refused with the same message as before,
    // it is just never parsed first -- so they are left active below,
    // alongside test_a_bare_manual_id_is_saved_unchanged.

    /*
    public function test_a_manual_g2g_product_url_with_a_query_param_is_extracted(): void
    {
        $this->actingAs($this->admin)
            ->postJson($this->url('/override'), [
                'product_id'     => $this->product->id,
                'g2g_product_id' => 'https://www.g2g.com/offer/gift-cards?product_id=freefire-diamonds-topup',
            ])
            ->assertOk()
            ->assertJsonPath('status', true);

        $this->assertDatabaseHas('marketplace_product_overrides', [
            'product_id'     => $this->product->id,
            'g2g_product_id' => 'freefire-diamonds-topup',
        ]);
    }

    public function test_a_manual_g2g_product_url_with_a_path_segment_is_extracted(): void
    {
        $this->actingAs($this->admin)
            ->postJson($this->url('/override'), [
                'product_id'     => $this->product->id,
                'g2g_product_id' => 'https://www.g2g.com/categories/gift-cards/freefire-diamonds-topup/',
            ])
            ->assertOk()
            ->assertJsonPath('status', true);

        $this->assertDatabaseHas('marketplace_product_overrides', [
            'product_id'     => $this->product->id,
            'g2g_product_id' => 'freefire-diamonds-topup',
        ]);
    }
    */

    public function test_a_url_ending_in_a_generic_path_segment_is_refused(): void
    {
        Queue::fake();

        $this->actingAs($this->admin)
            ->postJson($this->url('/override'), [
                'product_id'     => $this->product->id,
                'g2g_product_id' => 'https://www.g2g.com/offer/group?service_id=abc&brand_id=def',
            ])
            ->assertStatus(422)
            ->assertJsonPath('status', false)
            ->assertJsonPath('message', 'Could not find a valid G2G product ID in that value. Paste the exact product ID, or a G2G product URL that contains it.');

        $this->assertDatabaseMissing('marketplace_product_overrides', ['product_id' => $this->product->id]);
        Queue::assertNothingPushed();
    }

    /** A bare id or slug, typed by hand or sent by the picker, is unaffected. */
    public function test_a_bare_manual_id_is_saved_unchanged(): void
    {
        $this->actingAs($this->admin)
            ->postJson($this->url('/override'), [
                'product_id'     => $this->product->id,
                'g2g_product_id' => 'nflx-eur-25-eu',
            ])
            ->assertOk()
            ->assertJsonPath('status', true);

        $this->assertDatabaseHas('marketplace_product_overrides', [
            'product_id'     => $this->product->id,
            'g2g_product_id' => 'nflx-eur-25-eu',
        ]);
    }

    /** A URL that yields nothing usable is refused with a clear message, and saves nothing. */
    public function test_an_unparseable_manual_value_is_refused_with_a_message(): void
    {
        Queue::fake();

        $this->actingAs($this->admin)
            ->postJson($this->url('/override'), [
                'product_id'     => $this->product->id,
                'g2g_product_id' => 'https://www.g2g.com/',
            ])
            ->assertStatus(422)
            ->assertJsonPath('status', false)
            ->assertJsonPath('message', 'Could not find a valid G2G product ID in that value. Paste the exact product ID, or a G2G product URL that contains it.');

        $this->assertDatabaseMissing('marketplace_product_overrides', ['product_id' => $this->product->id]);
        Queue::assertNothingPushed();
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

    public function test_search_finds_by_product_name(): void
    {
        $this->actingAs($this->admin)
            ->get($this->url('?q=Aircash'))
            ->assertOk()
            ->assertSee('Aircash 10 EUR AT');

        $this->actingAs($this->admin)
            ->get($this->url('?q=NoSuchProduct'))
            ->assertOk()
            ->assertDontSee('Aircash 10 EUR AT');
    }

    public function test_search_finds_by_parsed_brand(): void
    {
        $this->actingAs($this->admin)
            ->get($this->url('?q=aircash'))
            ->assertOk()
            ->assertSee('Aircash 10 EUR AT');
    }

    public function test_brand_dropdown_filters_the_list(): void
    {
        $this->actingAs($this->admin)
            ->get($this->url('?brand=aircash'))
            ->assertOk()
            ->assertSee('Aircash 10 EUR AT');

        $this->actingAs($this->admin)
            ->get($this->url('?brand=amazon'))
            ->assertOk()
            ->assertDontSee('Aircash 10 EUR AT');
    }

    public function test_region_dropdown_filters_the_list(): void
    {
        $this->actingAs($this->admin)
            ->get($this->url('?region=AT'))
            ->assertOk()
            ->assertSee('Aircash 10 EUR AT');

        $this->actingAs($this->admin)
            ->get($this->url('?region=US'))
            ->assertOk()
            ->assertDontSee('Aircash 10 EUR AT');
    }

    /** Clearing every filter (bare status only) returns to the normal, unfiltered list. */
    public function test_clearing_filters_returns_the_normal_list(): void
    {
        $this->actingAs($this->admin)
            ->get($this->url('?q=NoSuchProduct&brand=amazon&region=US'))
            ->assertOk()
            ->assertDontSee('Aircash 10 EUR AT');

        $this->actingAs($this->admin)
            ->get($this->url('?status=pending'))
            ->assertOk()
            ->assertSee('Aircash 10 EUR AT');
    }

    /** Pagination links must carry every active filter forward, not just the page number. */
    public function test_pagination_links_preserve_active_filters(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $product = Product::create([
                'slug' => "aircash-filler-{$i}",
                'name' => "Aircash Filler {$i}",
            ]);

            MarketplaceMatchReview::create([
                'product_id'      => $product->id,
                'product_name'    => $product->name,
                'parsed_brand'    => 'aircash',
                'parsed_region'   => 'AT',
                'best_score'      => 0.0,
                'candidate_count' => 1,
                'reason'          => 'filler row',
                'status'          => MarketplaceMatchReview::STATUS_PENDING,
            ]);
        }

        $response = $this->actingAs($this->admin)
            ->get($this->url('?q=Aircash&brand=aircash&region=AT'))
            ->assertOk();

        $response->assertSee('brand=aircash', false);
        $response->assertSee('region=AT', false);
        $response->assertSee('q=Aircash', false);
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

    // ------------------------------------------------------- supplier filter

    /** With no supplier picked ("All Suppliers"), nothing changes -- every review still shows, offer or not. */
    public function test_all_suppliers_shows_every_review(): void
    {
        $this->offer($this->product, 'relograde');

        $other = Product::create(['slug' => 'zendit-review-product', 'name' => 'Zendit Review Product']);
        $this->offer($other, 'zendit');
        MarketplaceMatchReview::create([
            'product_id'      => $other->id,
            'product_name'    => $other->name,
            'parsed_brand'    => 'zenditbrand',
            'best_score'      => 0.0,
            'candidate_count' => 1,
            'reason'          => 'no match',
            'status'          => MarketplaceMatchReview::STATUS_PENDING,
        ]);

        $this->actingAs($this->admin)
            ->get($this->url())
            ->assertOk()
            ->assertSee('Aircash 10 EUR AT')
            ->assertSee('Zendit Review Product');
    }

    /** Picking a supplier shows only reviews for products that supplier actually offers. */
    public function test_supplier_dropdown_filters_the_list(): void
    {
        $this->offer($this->product, 'relograde');

        $other = Product::create(['slug' => 'zendit-review-product', 'name' => 'Zendit Review Product']);
        $this->offer($other, 'zendit');
        MarketplaceMatchReview::create([
            'product_id'      => $other->id,
            'product_name'    => $other->name,
            'parsed_brand'    => 'zenditbrand',
            'best_score'      => 0.0,
            'candidate_count' => 1,
            'reason'          => 'no match',
            'status'          => MarketplaceMatchReview::STATUS_PENDING,
        ]);

        $this->actingAs($this->admin)
            ->get($this->url('?supplier=relograde'))
            ->assertOk()
            ->assertSee('Aircash 10 EUR AT')
            ->assertDontSee('Zendit Review Product');

        $this->actingAs($this->admin)
            ->get($this->url('?supplier=zendit'))
            ->assertOk()
            ->assertDontSee('Aircash 10 EUR AT')
            ->assertSee('Zendit Review Product');
    }

    /** A product backed by more than one supplier must match on any of them, not just the first. */
    public function test_supplier_dropdown_matches_a_product_with_multiple_supplier_offers(): void
    {
        $this->offer($this->product, 'relograde');
        $this->offer($this->product, 'keybin');

        $this->actingAs($this->admin)
            ->get($this->url('?supplier=keybin'))
            ->assertOk()
            ->assertSee('Aircash 10 EUR AT');
    }

    /** The supplier filter narrows the same way brand/region already do -- combining them is a plain AND. */
    public function test_supplier_filter_combines_with_existing_search_and_brand_filter(): void
    {
        $this->offer($this->product, 'relograde');

        $other = Product::create(['slug' => 'other-relograde-product', 'name' => 'Other Relograde Product']);
        $this->offer($other, 'relograde');
        MarketplaceMatchReview::create([
            'product_id'      => $other->id,
            'product_name'    => $other->name,
            'parsed_brand'    => 'otherbrand',
            'best_score'      => 0.0,
            'candidate_count' => 1,
            'reason'          => 'no match',
            'status'          => MarketplaceMatchReview::STATUS_PENDING,
        ]);

        // Same supplier, but the search term only matches the Aircash product.
        $this->actingAs($this->admin)
            ->get($this->url('?supplier=relograde&q=Aircash'))
            ->assertOk()
            ->assertSee('Aircash 10 EUR AT')
            ->assertDontSee('Other Relograde Product');

        // Same supplier, but the brand filter only matches the Aircash product.
        $this->actingAs($this->admin)
            ->get($this->url('?supplier=relograde&brand=aircash'))
            ->assertOk()
            ->assertSee('Aircash 10 EUR AT')
            ->assertDontSee('Other Relograde Product');

        // A supplier that offers neither product must return neither, even
        // though the brand filter alone would have matched the Aircash one.
        $this->actingAs($this->admin)
            ->get($this->url('?supplier=zendit&brand=aircash'))
            ->assertOk()
            ->assertDontSee('Aircash 10 EUR AT');
    }

    /** Pagination links must carry the supplier filter forward, same as every other active filter. */
    public function test_pagination_links_preserve_the_supplier_filter(): void
    {
        $this->offer($this->product, 'relograde');

        for ($i = 0; $i < 30; $i++) {
            $product = Product::create([
                'slug' => "relograde-filler-{$i}",
                'name' => "Relograde Filler {$i}",
            ]);
            $this->offer($product, 'relograde');

            MarketplaceMatchReview::create([
                'product_id'      => $product->id,
                'product_name'    => $product->name,
                'parsed_brand'    => 'aircash',
                'parsed_region'   => 'AT',
                'best_score'      => 0.0,
                'candidate_count' => 1,
                'reason'          => 'filler row',
                'status'          => MarketplaceMatchReview::STATUS_PENDING,
            ]);
        }

        $response = $this->actingAs($this->admin)
            ->get($this->url('?supplier=relograde'))
            ->assertOk();

        $response->assertSee('supplier=relograde', false);
    }
}
