<?php

namespace Tests\Feature;

use App\Models\G2GOffer;
use App\Models\User;
use App\Services\G2GService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Editing an offer with no recorded attributes used to silently substitute
 * one hardcoded attribute_group_id/attribute_id pair for every category --
 * which G2G's own API accepts for some categories and rejects for others
 * (confirmed live: "mandatory attribute 'PSN Gift Card (FI)' does not exist
 * in offer_attributes"). This refuses instead, pointing at the real fix
 * (re-running the product sync, which resolves real attributes from G2G).
 */
class G2GOfferAttributeGuardTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function offer(array $overrides = []): G2GOffer
    {
        return G2GOffer::create(array_merge([
            'offer_id'    => 'G2GOFFER-1',
            'product_id'  => 'g2g-product-abc',
            'service_id'  => 'g2g-service-abc',
            'brand_id'    => 'g2g-brand-abc',
            'offer_title' => 'Amazon 50 EUR',
            'unit_price'  => 45.00,
            'currency'    => 'EUR',
        ], $overrides));
    }

    private function validPayload(): array
    {
        return [
            'offer_title'          => 'Amazon 50 EUR',
            'description'          => 'A fifty euro Amazon gift card, delivered instantly.',
            'currency'             => 'EUR',
            'unit_price'           => 45.00,
            'api_qty'              => 10,
            'min_qty'              => 1,
            'low_stock_alert_qty'  => 2,
            'sales_territory_type' => 'global',
        ];
    }

    public function test_an_offer_with_no_attributes_at_all_is_refused_not_guessed(): void
    {
        $offer = $this->offer(['offer_attributes' => null]);

        $this->actingAs($this->admin())
            ->patchJson(route('admin.g2g.offers.update', $offer), $this->validPayload())
            ->assertStatus(422)
            ->assertJsonValidationErrors(['offer_attributes_json']);
    }

    public function test_an_offer_with_recorded_attributes_can_still_be_updated(): void
    {
        $offer = $this->offer([
            'offer_attributes' => [['attribute_group_id' => 'real-group', 'attribute_id' => 'real-attribute']],
        ]);

        $this->mock(G2GService::class, function (MockInterface $m) use ($offer) {
            $m->shouldReceive('upsertOffer')->once()->andReturn(['payload' => ['offer_id' => $offer->offer_id]]);
        });

        $this->actingAs($this->admin())
            ->patchJson(route('admin.g2g.offers.update', $offer), $this->validPayload())
            ->assertOk()
            ->assertJson(['status' => true]);
    }
}
