<?php

namespace Tests\Feature;

use App\Models\MarketplaceOrder;
use App\Models\SyncLog;
use App\Models\User;
use App\Models\WebhookEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The order page leads with what to do, and shows what happened to the order.
 * Display only: none of this changes how an order is bought or delivered.
 */
class OrderPageSummaryTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function order(array $fulfilment = ['fulfillment_status' => 'held']): MarketplaceOrder
    {
        MarketplaceOrder::create([
            'marketplace' => 'g2g', 'order_id' => 'ORD-S1', 'order_status' => 'to_deliver', 'purchased_qty' => 1,
        ]);
        MarketplaceOrder::reference('g2g', 'ORD-S1')->update($fulfilment + ['payment_confirmed_at' => now()]);

        return MarketplaceOrder::reference('g2g', 'ORD-S1')->first();
    }

    private function openOrder(MarketplaceOrder $order)
    {
        return $this->actingAs($this->admin())->withoutVite()->get(route('admin.g2g.orders.view', $order->id));
    }

    public function test_a_held_order_leads_with_what_to_do_and_a_push_button(): void
    {
        $this->openOrder($this->order())
            ->assertOk()
            ->assertSee('What to do')
            ->assertSee('Held - not bought yet. Retry it, or push a code by hand')
            ->assertSee('Push a code to G2G')
            ->assertSee('Push code to G2G')
            ->assertSee('Reconcile');
    }

    public function test_a_delivered_order_has_no_push_button(): void
    {
        $this->openOrder($this->order(['fulfillment_status' => 'purchased']))
            ->assertOk()
            ->assertSee('What to do')
            ->assertDontSee('Push code to');
    }

    public function test_the_timeline_lists_what_happened_in_plain_words(): void
    {
        $order = $this->order();

        WebhookEvent::create(['marketplace' => 'g2g', 'event_id' => 'E1', 'event_type' => 'order.confirmed', 'order_id' => 'ORD-S1', 'status' => 'processed', 'payload' => []]);
        WebhookEvent::create(['marketplace' => 'g2g', 'event_id' => 'E2', 'event_type' => 'order.api_delivery', 'order_id' => 'ORD-S1', 'status' => 'processed', 'payload' => []]);
        SyncLog::create(['provider' => 'relograde', 'type' => 'order_purchase', 'entity' => 'MarketplaceOrder', 'entity_id' => 'ORD-S1', 'status' => 'failed', 'message' => 'No supplier currently has product 5 in stock.']);

        $this->openOrder($order)
            ->assertOk()
            ->assertSee('What happened to this order')
            ->assertSee('Payment confirmed')
            ->assertSee('The marketplace asked for the code')
            ->assertSee('Supplier purchase: did not go through')
            ->assertSee('No supplier currently has product 5 in stock.');
    }

    public function test_the_timeline_only_shows_this_orders_entries(): void
    {
        $order = $this->order();

        WebhookEvent::create(['marketplace' => 'g2g', 'event_id' => 'E9', 'event_type' => 'order.refunded', 'order_id' => 'OTHER-ORDER', 'status' => 'processed', 'payload' => []]);

        $this->openOrder($order)->assertOk()->assertDontSee('Order refunded');
    }

    public function test_an_order_with_no_history_says_so(): void
    {
        $this->openOrder($this->order())->assertOk()->assertSee('Nothing has been recorded for this order yet.');
    }

    public function test_a_failed_message_is_shown_as_a_problem_with_its_reason(): void
    {
        $order = $this->order();

        WebhookEvent::create(['marketplace' => 'g2g', 'event_id' => 'E3', 'event_type' => 'order.confirmed', 'order_id' => 'ORD-S1', 'status' => 'failed', 'error' => 'boom happened', 'payload' => []]);

        $this->openOrder($order)->assertOk()->assertSee('We could not process this message: boom happened');
    }

    // ------------------------------------------------------------ the money table

    /** A held order whose mapping lists a cost in EUR, sold in the given currency. */
    private function mappedOrder(string $saleCurrency): MarketplaceOrder
    {
        $product = \App\Models\Product::create(['slug' => 'amazon-10', 'name' => 'Amazon 10']);

        \Illuminate\Support\Facades\DB::table('g2g_product_mappings')->insert([
            'product_id' => $product->id, 'g2g_product_id' => 'P-1', 'g2g_offer_id' => 'O-1',
            'supplier_cost' => 10.00, 'markup_percentage_stored' => '19', 'created_at' => now(), 'updated_at' => now(),
        ]);

        MarketplaceOrder::create([
            'marketplace' => 'g2g', 'order_id' => 'ORD-S1', 'order_status' => 'to_deliver', 'purchased_qty' => 1,
            'product_id' => 'P-1', 'offer_id' => 'O-1', 'unit_price' => 17.69, 'amount' => 17.69, 'currency' => $saleCurrency,
        ]);

        return MarketplaceOrder::reference('g2g', 'ORD-S1')->first();
    }

    public function test_the_ledger_converts_the_cost_into_the_sale_currency(): void
    {
        config(['services.pricing.retail_currency' => 'EUR']);

        $this->mock(\App\Services\CurrencyConverter::class, function ($m) {
            $m->shouldReceive('knows')->andReturn(true);
            $m->shouldReceive('toUsd')->andReturn(11.0);
            $m->shouldReceive('fromUsd')->andReturn(8.6);
        });

        $this->openOrder($this->mappedOrder('GBP'))
            ->assertOk()
            ->assertSee('10.00 EUR')
            ->assertSee('8.60 GBP')            // the cost, in the currency the order was sold in
            ->assertSee('+9.09 GBP');          // 17.69 - 8.60
    }

    public function test_the_ledger_does_not_invent_a_loss_when_there_is_no_exchange_rate(): void
    {
        config(['services.pricing.retail_currency' => 'EUR']);

        $this->mock(\App\Services\CurrencyConverter::class, fn ($m) => $m->shouldReceive('knows')->andReturn(false));

        $this->openOrder($this->mappedOrder('GBP'))
            ->assertOk()
            ->assertSee('Cannot be worked out: the cost is in EUR and the sale in GBP, and there is no exchange rate.')
            ->assertDontSee('-11.06')
            ->assertDontSee('Profit Retention Efficiency');
    }

    public function test_the_ledger_needs_no_conversion_when_the_currencies_match(): void
    {
        config(['services.pricing.retail_currency' => 'EUR']);

        $this->openOrder($this->mappedOrder('EUR'))
            ->assertOk()
            ->assertSee('10.00 EUR')
            ->assertSee('+7.69 EUR')
            ->assertSee('Profit Retention Efficiency');
    }
}
