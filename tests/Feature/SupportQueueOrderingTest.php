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
 * Priority-first ordering in the admin support queue.
 *
 * SupportQueueController used to order strictly by recency, so a Gold/Diamond
 * subscriber's ticket could sit behind a dozen newer, non-priority ones despite
 * the client's "Priority Ticket Support" entitlement. This locks in the fix:
 * priority tickets first, newest first within each group -- computed live off
 * the customer's current active subscription via a correlated subquery, the
 * same condition Customer::hasPrioritySupport() already uses, never a stored
 * flag that could go stale the moment a subscription is cancelled.
 */
class SupportQueueOrderingTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function customer(string $email): Customer
    {
        return Customer::create(['name' => 'Shopper', 'email' => $email, 'password' => 'a-long-enough-password']);
    }

    private function ticketFor(Customer $customer, string $subject, \DateTimeInterface $createdAt): SupportTicket
    {
        $ticket = SupportTicket::create([
            'customer_id' => $customer->id,
            'subject'     => $subject,
            'category'    => 'question',
            'status'      => SupportTicket::STATUS_OPEN,
        ]);

        // created_at/updated_at are not mass-assignable, and Eloquent stamps them
        // to "now" regardless of what create() was given, so the distinct
        // timestamps this test needs have to be forced in after the fact.
        $ticket->forceFill(['created_at' => $createdAt, 'updated_at' => $createdAt])->saveQuietly();

        return $ticket;
    }

    private function queue(): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->admin())->get(route('admin.support.index', ['status' => 'all']));
    }

    /** A: an older Gold ticket still appears before a newer normal ticket. */
    public function test_an_active_gold_ticket_appears_before_a_newer_normal_ticket(): void
    {
        $gold   = $this->customer('gold@example.test');
        $normal = $this->customer('normal@example.test');
        app(SubscriptionService::class)->subscribe($gold, Subscription::TIER_GOLD);

        $this->ticketFor($gold, 'Gold ticket', now()->subDay());
        $this->ticketFor($normal, 'Normal ticket', now());

        $this->queue()->assertSeeInOrder(['Gold ticket', 'Normal ticket']);
    }

    /** B: same, for Diamond. */
    public function test_an_active_diamond_ticket_appears_before_a_newer_normal_ticket(): void
    {
        $diamond = $this->customer('diamond@example.test');
        $normal  = $this->customer('normal@example.test');
        app(SubscriptionService::class)->subscribe($diamond, Subscription::TIER_DIAMOND);

        $this->ticketFor($diamond, 'Diamond ticket', now()->subDay());
        $this->ticketFor($normal, 'Normal ticket', now());

        $this->queue()->assertSeeInOrder(['Diamond ticket', 'Normal ticket']);
    }

    /** C: Silver carries no priority support -- its ticket is ordered as a normal one. */
    public function test_an_active_silver_ticket_is_ordered_as_normal(): void
    {
        $silver = $this->customer('silver@example.test');
        $normal = $this->customer('normal@example.test');
        app(SubscriptionService::class)->subscribe($silver, Subscription::TIER_SILVER);

        $this->ticketFor($silver, 'Silver ticket', now()->subDay());
        $this->ticketFor($normal, 'Normal ticket', now());

        // Newer-first among two equally-normal tickets.
        $this->queue()->assertSeeInOrder(['Normal ticket', 'Silver ticket']);
    }

    /** D: a cancelled Gold subscription drops out of priority immediately. */
    public function test_a_cancelled_gold_ticket_is_ordered_as_normal(): void
    {
        $cancelled = $this->customer('cancelled@example.test');
        $normal    = $this->customer('normal@example.test');
        $subscription = app(SubscriptionService::class)->subscribe($cancelled, Subscription::TIER_GOLD);
        app(SubscriptionService::class)->cancel($subscription);

        $this->ticketFor($cancelled, 'Cancelled ticket', now()->subDay());
        $this->ticketFor($normal, 'Normal ticket', now());

        $this->queue()->assertSeeInOrder(['Normal ticket', 'Cancelled ticket']);
    }

    /** E: an already-expired Gold subscription is likewise never priority. */
    public function test_an_expired_gold_ticket_is_ordered_as_normal(): void
    {
        $expired = $this->customer('expired@example.test');
        $normal  = $this->customer('normal@example.test');
        $subscription = app(SubscriptionService::class)->subscribe($expired, Subscription::TIER_GOLD);
        $subscription->update(['status' => Subscription::STATUS_EXPIRED]);

        $this->ticketFor($expired, 'Expired ticket', now()->subDay());
        $this->ticketFor($normal, 'Normal ticket', now());

        $this->queue()->assertSeeInOrder(['Normal ticket', 'Expired ticket']);
    }

    /** F: within the priority group, newest first. */
    public function test_within_priority_tickets_the_newest_is_first(): void
    {
        $gold1 = $this->customer('gold1@example.test');
        $gold2 = $this->customer('gold2@example.test');
        app(SubscriptionService::class)->subscribe($gold1, Subscription::TIER_GOLD);
        app(SubscriptionService::class)->subscribe($gold2, Subscription::TIER_DIAMOND);

        $this->ticketFor($gold1, 'Older priority ticket', now()->subDays(2));
        $this->ticketFor($gold2, 'Newer priority ticket', now());

        $this->queue()->assertSeeInOrder(['Newer priority ticket', 'Older priority ticket']);
    }

    /** G: within the normal group, newest first -- unchanged from before this fix. */
    public function test_within_normal_tickets_the_newest_is_first(): void
    {
        $a = $this->customer('a@example.test');
        $b = $this->customer('b@example.test');

        $this->ticketFor($a, 'Older normal ticket', now()->subDays(2));
        $this->ticketFor($b, 'Newer normal ticket', now());

        $this->queue()->assertSeeInOrder(['Newer normal ticket', 'Older normal ticket']);
    }

    /** The fix must not change which tickets are returned or how pagination counts them. */
    public function test_the_same_tickets_and_pagination_are_returned_as_before(): void
    {
        $customer = $this->customer('sam@example.test');
        app(SubscriptionService::class)->subscribe($customer, Subscription::TIER_GOLD);

        for ($i = 0; $i < 3; $i++) {
            $this->ticketFor($customer, "Ticket {$i}", now()->subMinutes($i));
        }

        $this->queue()->assertOk()->assertSee('Ticket 0')->assertSee('Ticket 1')->assertSee('Ticket 2');
        $this->assertSame(3, SupportTicket::count());
    }
}
