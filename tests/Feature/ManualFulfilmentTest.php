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

    private function g2aOrder(string $reservationStatus = 'confirmed', ?string $fulfillment = 'held', string $id = 'G2A-1'): MarketplaceOrder
    {
        \App\Models\G2AReservation::create([
            'reservation_id' => 'RES-'.$id, 'status' => $reservationStatus,
            'items' => [], 'expires_at' => now()->addHour(), 'g2a_order_id' => explode('#', $id)[0],
        ]);

        MarketplaceOrder::create(['marketplace' => 'g2a', 'order_id' => $id, 'purchased_qty' => 1]);
        MarketplaceOrder::reference('g2a', $id)->update(['fulfillment_status' => $fulfillment]);

        return MarketplaceOrder::reference('g2a', $id)->first();
    }

    public function test_g2a_code_is_saved_and_order_marked_purchased_without_calling_g2g(): void
    {
        $service = $this->service(null);   // G2G must not be contacted at all

        $result = $service->push($this->g2aOrder(), ['KEY-123'], 'admin');

        $this->assertTrue($result['ok'], $result['message']);
        $fresh = MarketplaceOrder::reference('g2a', 'G2A-1')->first();
        $this->assertSame('purchased', $fresh->fulfillment_status);
        $this->assertSame('manual', $fresh->fulfillment_supplier);
        $this->assertSame(1, OrderDelivery::where('marketplace', 'g2a')->where('order_reference', 'G2A-1')->count());
    }

    public function test_g2a_is_locked_when_reservation_was_released_or_expired(): void
    {
        $service = $this->service(null);

        $this->assertStringContainsString('released', $service->push($this->g2aOrder('released'), ['K'], 'admin')['message']);

        $this->assertStringContainsString('expired', $service->push($this->g2aOrder('expired', 'held', 'G2A-2'), ['K'], 'admin')['message']);

        $this->assertSame(0, OrderDelivery::count());
    }

    public function test_g2a_is_locked_without_a_confirmed_g2a_order(): void
    {
        $service = $this->service(null);
        MarketplaceOrder::create(['marketplace' => 'g2a', 'order_id' => 'G2A-X', 'purchased_qty' => 1]);

        $result = $service->push(MarketplaceOrder::reference('g2a', 'G2A-X')->first(), ['K'], 'admin');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('has not confirmed', $result['message']);
    }

    public function test_g2a_cannot_be_delivered_twice_or_while_a_purchase_is_in_progress(): void
    {
        $service = $this->service(null);

        $this->assertStringContainsString('already been delivered', $service->push($this->g2aOrder('confirmed', 'purchased'), ['K'], 'admin')['message']);
        $this->assertStringContainsString('in progress', $service->push($this->g2aOrder('confirmed', 'claimed', 'G2A-3'), ['K'], 'admin')['message']);
    }

    public function test_g2a_multi_item_order_uses_the_base_order_reservation(): void
    {
        $service = $this->service(null);

        $this->assertTrue($service->push($this->g2aOrder('confirmed', 'held', 'G2A-9#1'), ['K'], 'admin')['ok']);
    }

    public function test_g2a_inventory_poll_returns_the_manual_code_and_never_rebuys(): void
    {
        $service = $this->service(null);
        $service->push($this->g2aOrder(), ['KEY-123'], 'admin');

        $result = app(\App\Services\Fulfilment\G2AReservationService::class)->inventory('G2A-1');

        $this->assertSame('ready', $result['status']);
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

    private function storeDeliveryRequest(array $summary, string $eventId = 'EV-1'): void
    {
        \App\Models\WebhookEvent::create([
            'marketplace' => 'g2g', 'event_id' => $eventId, 'event_type' => 'order.api_delivery', 'order_id' => 'ORD-1',
            'status' => 'processed',
            'payload' => ['event_type' => 'order.api_delivery', 'payload' => ['order_id' => 'ORD-1', 'delivery_summary' => $summary]],
        ]);
    }

    /** Orders that arrived before the id was read from delivery_summary can still be delivered. */
    public function test_a_missing_delivery_id_is_recovered_from_the_stored_g2g_message(): void
    {
        Queue::fake();
        $order = $this->order();
        MarketplaceOrder::reference('g2g', 'ORD-1')->update(['g2g_delivery_id' => null]);
        $this->storeDeliveryRequest(['delivery_id' => 'DLV-STORED', 'delivery_mode' => 'api']);

        $this->mock(G2GService::class, function (MockInterface $m) {
            $m->shouldReceive('orderDetails')->andReturn(['payload' => ['order_status' => 'to_deliver']]);
            $m->shouldReceive('deliverOrderCodes')->once()->with('ORD-1', 'DLV-STORED', \Mockery::type('array'))->andReturn([]);
        });

        $result = app(ManualFulfilment::class)->push(MarketplaceOrder::reference('g2g', 'ORD-1')->first(), ['ABCD-1234'], 'admin');

        $this->assertTrue($result['ok'], $result['message']);
        $this->assertSame('DLV-STORED', MarketplaceOrder::reference('g2g', 'ORD-1')->first()->g2g_delivery_id);
    }

    public function test_the_newest_delivery_request_wins(): void
    {
        $this->order();
        MarketplaceOrder::reference('g2g', 'ORD-1')->update(['g2g_delivery_id' => null]);
        $this->storeDeliveryRequest([['delivery_id' => 'OLD']], 'EV-1');
        $this->storeDeliveryRequest([['delivery_id' => 'NEW']], 'EV-2');

        $this->assertSame('NEW', app(ManualFulfilment::class)->deliveryIdFor(MarketplaceOrder::reference('g2g', 'ORD-1')->first()));
    }

    /** G2G stamps each delivery request with an expiry; past it, the lock says so. */
    public function test_an_expired_delivery_request_is_locked_as_timed_out(): void
    {
        $service = $this->service(['payload' => ['order_status' => 'to_deliver']]);
        $order = $this->order();
        $this->storeDeliveryRequest(['delivery_id' => 'DLV-1', 'expired_at' => now()->subHour()->getTimestampMs()]);

        $result = $service->check($order);

        $this->assertFalse($result['ok']);
        $this->assertSame('Cannot fulfill: order delivery timed out.', $result['reason']);
    }

    public function test_a_delivery_request_that_has_not_expired_is_allowed(): void
    {
        $service = $this->service(['payload' => ['order_status' => 'to_deliver']]);
        $order = $this->order();
        $this->storeDeliveryRequest(['delivery_id' => 'DLV-1', 'expired_at' => now()->addHours(5)->getTimestampMs()]);

        $this->assertTrue($service->check($order)['ok']);
    }

    public function test_an_unreadable_expiry_does_not_lock_the_order(): void
    {
        $service = $this->service(['payload' => ['order_status' => 'to_deliver']]);
        $order = $this->order();
        $this->storeDeliveryRequest(['delivery_id' => 'DLV-1', 'expired_at' => 'not a time']);

        $this->assertTrue($service->check($order)['ok']);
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
            ->assertSee('Push code to G2G');
    }

    public function test_order_page_hides_manual_delivery_card_once_delivered(): void
    {
        $this->service(null);
        $order = $this->order(['fulfillment_status' => 'purchased']);

        $this->actingAs($this->admin())->withoutVite()
            ->get(route('admin.g2g.orders.view', $order->id))
            ->assertOk()
            ->assertDontSee('Push code to');
    }

    // -------------------------------------------- replacement codes (case opened)

    /**
     * The client's own ask: a way to manually push a replacement code for an
     * order that already received one, when G2G has opened a case and sent a
     * new delivery request for it.
     */
    public function test_a_case_opened_replacement_can_be_pushed_after_delivery(): void
    {
        Queue::fake();
        $this->order(['fulfillment_status' => 'purchased']);
        MarketplaceOrder::reference('g2g', 'ORD-1')->update(['g2g_delivery_status' => 'submitted']);
        $this->storeDeliveryRequest(['delivery_id' => 'DLV-REPLACEMENT', 'case_id' => 'CASE-1']);

        $this->mock(G2GService::class, function (MockInterface $m) {
            $m->shouldReceive('orderDetails')->andReturn(['payload' => ['order_status' => 'delivered']]);
            $m->shouldReceive('deliverOrderCodes')->once()->with('ORD-1', 'DLV-REPLACEMENT', \Mockery::type('array'))->andReturn([]);
        });

        $result = app(ManualFulfilment::class)->push(MarketplaceOrder::reference('g2g', 'ORD-1')->first(), ['NEW-CODE'], 'admin');

        $this->assertTrue($result['ok'], $result['message']);
        $this->assertStringContainsString('Replacement code sent', $result['message']);
        $this->assertSame('DLV-REPLACEMENT', MarketplaceOrder::reference('g2g', 'ORD-1')->first()->g2g_delivery_id);
    }

    /** The original, already-known-bad code must never be resent alongside the replacement. */
    public function test_a_replacement_push_sends_only_the_new_code_not_the_original(): void
    {
        Queue::fake();
        $order = $this->order(['fulfillment_status' => 'purchased']);
        MarketplaceOrder::reference('g2g', 'ORD-1')->update(['g2g_delivery_status' => 'submitted']);

        app(\App\Services\Fulfilment\DeliveryRecorder::class)->record(
            marketplace: 'g2g',
            orderReference: 'ORD-1',
            items: [\App\Services\Suppliers\Data\DeliveredItem::fromSupplier('ORIGINAL-WRONG-CODE')],
            supplierKey: 'manual',
            supplierReference: 'manual:admin',
        );

        $this->storeDeliveryRequest(['delivery_id' => 'DLV-REPLACEMENT', 'case_id' => 'CASE-1']);

        $sentCodes = null;
        $this->mock(G2GService::class, function (MockInterface $m) use (&$sentCodes) {
            $m->shouldReceive('orderDetails')->andReturn(['payload' => ['order_status' => 'delivered']]);
            $m->shouldReceive('deliverOrderCodes')
                ->once()
                ->with('ORD-1', 'DLV-REPLACEMENT', \Mockery::on(function ($codes) use (&$sentCodes) {
                    $sentCodes = $codes;

                    return true;
                }))
                ->andReturn([]);
        });

        app(ManualFulfilment::class)->push(MarketplaceOrder::reference('g2g', 'ORD-1')->first(), ['REAL-NEW-CODE'], 'admin');

        $this->assertCount(1, $sentCodes);
        $this->assertSame('REAL-NEW-CODE', $sentCodes[0]['content']);
        $this->assertSame(2, OrderDelivery::where('order_reference', 'ORD-1')->count(), 'Both stay on our own record, only the new one is sent');
    }

    /** A newer delivery request with no case behind it is not a replacement -- stays locked. */
    public function test_a_newer_delivery_request_with_no_case_id_does_not_unlock_a_delivered_order(): void
    {
        $order = $this->order(['fulfillment_status' => 'purchased']);
        $this->storeDeliveryRequest(['delivery_id' => 'DLV-OTHER']);

        $service = $this->service(null);

        $result = $service->push($order, ['X'], 'admin');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('already been delivered', $result['message']);
    }

    /** The exact id already delivered for, repeated (a webhook retry), is not a replacement. */
    public function test_the_same_delivery_id_repeated_is_not_treated_as_a_replacement(): void
    {
        $order = $this->order(['fulfillment_status' => 'purchased']);
        $this->storeDeliveryRequest(['delivery_id' => 'DLV-1', 'case_id' => 'CASE-1']);

        $service = $this->service(null);

        $result = $service->push($order, ['X'], 'admin');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('already been delivered', $result['message']);
    }

    public function test_replacement_delivery_id_for_reports_a_pending_case_replacement(): void
    {
        $this->order(['fulfillment_status' => 'purchased']);
        $this->storeDeliveryRequest(['delivery_id' => 'DLV-REPLACEMENT', 'case_id' => 'CASE-1']);

        $this->assertSame(
            'DLV-REPLACEMENT',
            app(ManualFulfilment::class)->replacementDeliveryIdFor(MarketplaceOrder::reference('g2g', 'ORD-1')->first())
        );
    }

    public function test_replacement_delivery_id_for_is_null_without_a_case(): void
    {
        $this->order(['fulfillment_status' => 'purchased']);
        $this->storeDeliveryRequest(['delivery_id' => 'DLV-OTHER']);

        $this->assertNull(
            app(ManualFulfilment::class)->replacementDeliveryIdFor(MarketplaceOrder::reference('g2g', 'ORD-1')->first())
        );
    }

    public function test_replacement_delivery_id_for_is_null_when_not_yet_delivered(): void
    {
        $order = $this->order();
        $this->storeDeliveryRequest(['delivery_id' => 'DLV-1', 'case_id' => 'CASE-1']);

        $this->assertNull(app(ManualFulfilment::class)->replacementDeliveryIdFor($order));
    }

    public function test_order_page_shows_replacement_push_for_a_delivered_order_with_an_open_case(): void
    {
        $order = $this->order(['fulfillment_status' => 'purchased']);
        $this->storeDeliveryRequest(['delivery_id' => 'DLV-REPLACEMENT', 'case_id' => 'CASE-1']);

        $this->actingAs($this->admin())->withoutVite()
            ->get(route('admin.g2g.orders.view', $order->id))
            ->assertOk()
            ->assertSee('Manual Delivery')
            ->assertSee('Push replacement code to G2G')
            ->assertSee('G2G opened a case');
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
