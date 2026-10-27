<?php

namespace Tests\Feature;

use App\Models\MarketplaceOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The client's own ask: a red "New" tag, lasting 24 hours, on the orders
 * screen -- so an order that needs a look is obvious without reading every
 * row's timestamp.
 */
class G2GOrdersNewBadgeTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function order(string $orderId, \Carbon\Carbon $createdAt): MarketplaceOrder
    {
        $order = MarketplaceOrder::create([
            'marketplace'       => MarketplaceOrder::MARKETPLACE_G2G,
            'order_id'          => $orderId,
            'order_status'      => 'paid',
            'amount'            => 60.00,
            'unit_price'        => 60.00,
            'purchased_qty'     => 1,
            'currency'          => 'EUR',
            'checkout_currency' => 'EUR',
            'product_id'        => 'g2g-product-abc',
        ]);

        $order->forceFill(['created_at' => $createdAt])->save();

        return $order;
    }

    public function test_an_order_from_the_last_24_hours_shows_the_new_badge(): void
    {
        $this->order('ORDER-RECENT', now()->subHours(2));

        $response = $this->actingAs($this->admin())
            ->getJson(route('admin.g2g.orders.data').'?draw=1&start=0&length=10')
            ->assertOk();

        $this->assertStringContainsString('NEW', $response->json('data.0.created_at'));
    }

    public function test_an_order_older_than_24_hours_does_not_show_the_new_badge(): void
    {
        $this->order('ORDER-OLD', now()->subHours(25));

        $response = $this->actingAs($this->admin())
            ->getJson(route('admin.g2g.orders.data').'?draw=1&start=0&length=10')
            ->assertOk();

        $this->assertStringNotContainsString('NEW', $response->json('data.0.created_at'));
    }

    public function test_an_order_exactly_at_the_24_hour_boundary_no_longer_shows_the_badge(): void
    {
        $this->order('ORDER-BOUNDARY', now()->subHours(24)->subMinute());

        $response = $this->actingAs($this->admin())
            ->getJson(route('admin.g2g.orders.data').'?draw=1&start=0&length=10')
            ->assertOk();

        $this->assertStringNotContainsString('NEW', $response->json('data.0.created_at'));
    }
}
