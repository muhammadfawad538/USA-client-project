<?php

namespace Tests\Feature;

use App\Jobs\DeleteG2GOfferJob;
use App\Models\G2GOffer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Bulk-deleting several offers from the Offers table at once, mirroring the
 * single-offer delete (G2GOfferController::destroy) but for a checked
 * selection, the same way BulkListingToggleTest covers bulk enable/disable.
 */
class G2GOfferBulkDeleteTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function offer(string $offerId): G2GOffer
    {
        return G2GOffer::create([
            'marketplace'   => 'g2g',
            'offer_id'      => $offerId,
            'offer_title'   => 'Offer '.$offerId,
            'seller_id'     => 'seller-1',
            'product_id'    => 'g2g-product-1',
            'service_id'    => 'svc-1',
            'brand_id'      => 'brand-1',
            'currency'      => 'USD',
            'unit_price'    => 10,
            'available_qty' => 5,
            'api_qty'       => 5,
        ]);
    }

    public function test_selected_offers_are_dispatched_for_deletion(): void
    {
        Queue::fake();

        $a = $this->offer('offer-a');
        $b = $this->offer('offer-b');

        $this->actingAs($this->admin())
            ->postJson(route('admin.g2g.offers.bulk-delete'), ['offer_ids' => [$a->id, $b->id]])
            ->assertOk()
            ->assertJson(['status' => true]);

        Queue::assertPushed(DeleteG2GOfferJob::class, 2);
    }

    public function test_it_requires_at_least_one_offer_id(): void
    {
        $this->actingAs($this->admin())
            ->postJson(route('admin.g2g.offers.bulk-delete'), ['offer_ids' => []])
            ->assertStatus(422);
    }

    public function test_unknown_offer_ids_are_rejected(): void
    {
        $this->actingAs($this->admin())
            ->postJson(route('admin.g2g.offers.bulk-delete'), ['offer_ids' => [999999]])
            ->assertStatus(422);
    }
}
