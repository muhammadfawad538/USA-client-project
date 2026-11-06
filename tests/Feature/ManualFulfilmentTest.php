<?php

namespace Tests\Feature;

use App\Models\MarketplaceOrder;
use App\Models\OrderDelivery;
use App\Services\Fulfilment\ManualFulfilment;
use App\Services\G2GService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use Tests\TestCase;

class ManualFulfilmentTest extends TestCase
{
    use RefreshDatabase;

    private function order(array $over = []): MarketplaceOrder
    {
        MarketplaceOrder::create(array_merge([
            'marketplace'        => 'g2g',
            'order_id'           => 'ORD-1',
            'order_status'       => 'to_deliver',
            'purchased_qty'      => 1,
        ], array_diff_key($over, ['fulfillment_status' => 1])));

        MarketplaceOrder::reference('g2g', 'ORD-1')->update([
            'g2g_delivery_id'    => 'DLV-1',
            'fulfillment_status' => $over['fulfillment_status'] ?? 'held',
        ]);

        return MarketplaceOrder::reference('g2g', 'ORD-1')->first();
    }

    private function service(?array $live, bool $deliverFails = false, bool $expectDeliver = false): ManualFulfilment
    {
        $this->mock(G2GService::class, function (MockInterface $m) use ($live, $deliverFails, $expectDeliver) {
            $m->shouldReceive('orderDetails')->andReturn($live);

            if ($deliverFails) {
                $m->shouldReceive('deliverOrderCodes')->andThrow(new \Exception('rejected'));
            } elseif ($expectDeliver) {
                $m->shouldReceive('deliverOrderCodes')->once()->andReturn([]);
            } else {
                $m->shouldReceive('deliverOrderCodes')->never();
            }
        });

        return app(ManualFulfilment::class);
    }

    public function test_delivers_when_g2g_confirms_order_is_waiting(): void
    {
        Queue::fake();
        $service = $this->service(['payload' => ['order_status' => 'to_deliver']], expectDeliver: true);

        $result = $service->push($this->order(), ['ABCD-1234'], 'admin');

        $this->assertTrue($result['ok'], $result['message']);
        $fresh = MarketplaceOrder::reference('g2g', 'ORD-1')->first();
        $this->assertSame('purchased', $fresh->fulfillment_status);
        $this->assertSame('manual', $fresh->fulfillment_supplier);
        $this->assertSame('submitted', $fresh->g2g_delivery_status);
        $this->assertSame(1, OrderDelivery::where('order_reference', 'ORD-1')->count());
    }

    public function test_locks_when_buyer_cancelled(): void
    {
        $service = $this->service(['payload' => ['order_status' => 'cancelled']]);

        $result = $service->push($this->order(), ['ABCD-1234'], 'admin');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('cancelled by buyer', $result['message']);
        $this->assertSame(0, OrderDelivery::count());
    }

    public function test_locks_when_delivery_timed_out(): void
    {
        $service = $this->service(['payload' => ['order_status' => 'expired']]);

        $this->assertStringContainsString('timed out', $service->push($this->order(), ['X'], 'admin')['message']);
    }

    public function test_fails_closed_when_g2g_cannot_be_reached(): void
    {
        $service = $this->service(null);

        $result = $service->push($this->order(), ['ABCD-1234'], 'admin');

        $this->assertFalse($result['ok']);
        $this->assertSame('held', MarketplaceOrder::reference('g2g', 'ORD-1')->first()->fulfillment_status);
    }

    public function test_unrecognised_live_status_is_refused(): void
    {
        $service = $this->service(['payload' => ['order_status' => 'something_new']]);

        $this->assertFalse($service->check($this->order())['ok']);
    }

    public function test_paid_and_start_delivering_are_deliverable(): void
    {
        foreach (['paid', 'start_delivering'] as $status) {
            $service = $this->service(['payload' => ['order_status' => $status]]);

            $this->assertTrue($service->check($this->order())['ok'], $status);

            MarketplaceOrder::query()->delete();
        }
    }

    public function test_already_delivered_statuses_are_locked(): void
    {
        foreach (['delivered', 'partial_delivered', 'awaiting_buyer_confirmation'] as $status) {
            $service = $this->service(['payload' => ['order_status' => $status]]);

            $this->assertFalse($service->check($this->order())['ok'], $status);

            MarketplaceOrder::query()->delete();
        }
    }

    public function test_refuses_wrong_number_of_codes(): void
    {
        $service = $this->service(['payload' => ['order_status' => 'to_deliver']]);

        $result = $service->push($this->order(['purchased_qty' => 2]), ['ONLY-ONE'], 'admin');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('needs 2', $result['message']);
    }

    public function test_refuses_without_a_delivery_id(): void
    {
        $order = $this->order();
        MarketplaceOrder::reference('g2g', 'ORD-1')->update(['g2g_delivery_id' => null]);

        $service = $this->service(['payload' => ['order_status' => 'to_deliver']]);

        $this->assertFalse($service->check($order->refresh())['ok']);
    }

    public function test_cannot_deliver_an_order_twice(): void
    {
        $service = $this->service(['payload' => ['order_status' => 'to_deliver']]);
        $order = $this->order(['fulfillment_status' => 'purchased']);

        $this->assertStringContainsString('already been delivered', $service->push($order, ['X'], 'admin')['message']);
    }

    private function admin(): \App\Models\User
    {
        return \App\Models\User::factory()->create(['role' => \App\Models\User::ROLE_ADMIN]);
    }

    public function test_order_page_shows_manual_delivery_card_for_held_order(): void
    {
        $this->service(['payload' => ['order_status' => 'to_deliver']]);
        $order = $this->order();

        $this->actingAs($this->admin())->withoutVite()
            ->get(route('admin.g2g.orders.view', $order->id))
            ->assertOk()
            ->assertSee('Manual Delivery')
            ->assertSee('Push Key');
    }

    public function test_order_page_hides_manual_delivery_card_once_delivered(): void
    {
        $this->service(null);
        $order = $this->order(['fulfillment_status' => 'purchased']);

        $this->actingAs($this->admin())->withoutVite()
            ->get(route('admin.g2g.orders.view', $order->id))
            ->assertOk()
            ->assertDontSee('Push Key');
    }

    public function test_push_route_delivers_and_returns_success(): void
    {
        Queue::fake();
        $this->service(['payload' => ['order_status' => 'to_deliver']], expectDeliver: true);
        $order = $this->order();

        $this->actingAs($this->admin())
            ->postJson(route('admin.g2g.orders.manual.push', $order->id), ['codes' => "ABCD-1234\n"])
            ->assertOk()
            ->assertJson(['status' => 'success']);
    }

    public function test_push_route_is_locked_when_cancelled(): void
    {
        $this->service(['payload' => ['order_status' => 'cancelled']]);
        $order = $this->order();

        $this->actingAs($this->admin())
            ->postJson(route('admin.g2g.orders.manual.push', $order->id), ['codes' => 'ABCD-1234'])
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'Cannot fulfill: order cancelled by buyer.']);
    }

    public function test_failed_push_leaves_order_retryable(): void
    {
        Queue::fake();
        $service = $this->service(['payload' => ['order_status' => 'to_deliver']], deliverFails: true);

        $result = $service->push($this->order(), ['ABCD-1234'], 'admin');

        $this->assertFalse($result['ok']);
        $fresh = MarketplaceOrder::reference('g2g', 'ORD-1')->first();
        $this->assertSame('held', $fresh->fulfillment_status);
        $this->assertNull($fresh->g2g_delivery_submitted_at);
    }
}
