<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Subscription;
use App\Models\SupportTicket;
use App\Services\Storefront\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SupportTicketPriorityTest extends TestCase
{
    use RefreshDatabase;

    private function customer(): Customer
    {
        return Customer::create(['name' => 'Sam', 'email' => 'sam@example.test', 'password' => 'a-long-enough-password']);
    }

    private function ticketFor(Customer $customer): SupportTicket
    {
        return SupportTicket::create([
            'customer_id' => $customer->id,
            'marketplace' => 'storefront',
            'subject'     => 'Where is my order',
            'category'    => 'question',
        ]);
    }

    public function test_a_gold_subscribers_ticket_is_priority(): void
    {
        $customer = $this->customer();
        app(SubscriptionService::class)->subscribe($customer, Subscription::TIER_GOLD);

        $this->assertTrue($this->ticketFor($customer)->isPriority());
    }

    public function test_a_silver_subscribers_ticket_is_not_priority(): void
    {
        $customer = $this->customer();
        app(SubscriptionService::class)->subscribe($customer, Subscription::TIER_SILVER);

        $this->assertFalse($this->ticketFor($customer)->isPriority());
    }

    public function test_a_non_subscribers_ticket_is_not_priority(): void
    {
        $this->assertFalse($this->ticketFor($this->customer())->isPriority());
    }

    public function test_priority_stops_the_moment_a_subscription_is_cancelled(): void
    {
        $customer     = $this->customer();
        $subscription = app(SubscriptionService::class)->subscribe($customer, Subscription::TIER_DIAMOND);

        app(SubscriptionService::class)->cancel($subscription);

        $this->assertFalse($this->ticketFor($customer)->isPriority());
    }
}
