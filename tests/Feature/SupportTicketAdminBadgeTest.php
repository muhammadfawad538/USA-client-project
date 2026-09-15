<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Subscription;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\Storefront\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The "PRIORITY SUPPORT" badge admin staff see against a Gold/Diamond subscriber's
 * ticket — built on SupportTicket::isPriority(), which was already wired to the
 * active subscription tier in an earlier phase.
 */
class SupportTicketAdminBadgeTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function customer(string $email = 'sam@example.test'): Customer
    {
        return Customer::create(['name' => 'Sam Shopper', 'email' => $email, 'password' => 'a-long-enough-password']);
    }

    private function ticketFor(Customer $customer): SupportTicket
    {
        return SupportTicket::create([
            'customer_id' => $customer->id,
            'subject'     => 'Where is my order',
            'category'    => 'question',
            'status'      => SupportTicket::STATUS_OPEN,
        ]);
    }

    public function test_the_queue_shows_a_priority_badge_for_a_subscribers_ticket(): void
    {
        $customer = $this->customer();
        app(SubscriptionService::class)->subscribe($customer, Subscription::TIER_GOLD);
        $this->ticketFor($customer);

        $this->actingAs($this->admin())
            ->get(route('admin.support.index', ['status' => 'all']))
            ->assertOk()
            ->assertSee('Priority');
    }

    public function test_the_queue_does_not_badge_a_non_subscribers_ticket(): void
    {
        $this->ticketFor($this->customer());

        $this->actingAs($this->admin())
            ->get(route('admin.support.index', ['status' => 'all']))
            ->assertOk()
            ->assertDontSee('Priority');
    }

    public function test_the_ticket_detail_page_shows_the_priority_badge(): void
    {
        $customer = $this->customer();
        app(SubscriptionService::class)->subscribe($customer, Subscription::TIER_DIAMOND);
        $ticket = $this->ticketFor($customer);

        $this->actingAs($this->admin())
            ->get(route('admin.support.show', $ticket->reference))
            ->assertOk()
            ->assertSee('Priority support')
            ->assertSee('PRIORITY SUPPORT');
    }

    public function test_priority_stops_once_the_subscription_is_cancelled(): void
    {
        $customer     = $this->customer();
        $subscription = app(SubscriptionService::class)->subscribe($customer, Subscription::TIER_GOLD);
        app(SubscriptionService::class)->cancel($subscription);
        $this->ticketFor($customer);

        $this->actingAs($this->admin())
            ->get(route('admin.support.index', ['status' => 'all']))
            ->assertOk()
            ->assertDontSee('Priority');
    }
}
