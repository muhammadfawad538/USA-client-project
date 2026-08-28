<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Storefront support, and the access limit around it.
 *
 * The client asked for support staff to work in "an authorized and limited access
 * environment": handling queries, refunds and replacements without sight of supplier
 * credentials, pricing or listings. Two things have to hold for that to be true, and
 * both are easy to lose later:
 *
 *   a support account reaches the queue and nothing else
 *   a customer reads their own tickets and nobody else's, and never internal notes
 *
 * The access limit denies the trading side by default, so a screen added next month
 * is closed to support until somebody decides otherwise.
 */
class SupportTicketsTest extends TestCase
{
    use RefreshDatabase;

    private function customer(string $email = 'sam@example.test'): Customer
    {
        return Customer::create(['name' => 'Sam Shopper', 'email' => $email, 'password' => 'a-long-enough-password']);
    }

    private function support(): User
    {
        return User::factory()->create(['role' => User::ROLE_SUPPORT]);
    }

    private function ticketFor(Customer $customer, array $attributes = []): SupportTicket
    {
        return SupportTicket::create(array_merge([
            'customer_id' => $customer->id,
            'subject'     => 'My key does not work',
            'category'    => 'faulty',
            'status'      => SupportTicket::STATUS_OPEN,
        ], $attributes));
    }

    // -------------------------------------------------------- the customer

    public function test_a_customer_can_open_a_ticket(): void
    {
        $customer = $this->customer();

        $this->actingAs($customer, 'customer')
            ->post(route('shop.support.store'), [
                'subject'  => 'My key does not work',
                'category' => 'faulty',
                'body'     => 'It says the code is already used.',
            ])
            ->assertRedirect();

        $ticket = SupportTicket::first();

        $this->assertSame($customer->id, $ticket->customer_id);
        $this->assertSame(1, $ticket->messages()->count());
        $this->assertStringStartsWith('DV-', $ticket->reference);
    }

    /** A reference someone can read out over chat, not a row number. */
    public function test_each_ticket_gets_its_own_reference(): void
    {
        $customer = $this->customer();

        $first  = $this->ticketFor($customer);
        $second = $this->ticketFor($customer);

        $this->assertNotSame($first->reference, $second->reference);
    }

    /**
     * The one that matters most on this screen.
     *
     * A ticket carries someone's order history and email, so reading another
     * customer's is reading their personal data.
     */
    public function test_a_customer_cannot_read_someone_elses_ticket(): void
    {
        $theirs = $this->ticketFor($this->customer('other@example.test'));

        $this->actingAs($this->customer(), 'customer')
            ->get(route('shop.support.show', $theirs->reference))
            ->assertNotFound();
    }

    public function test_a_customer_cannot_reply_to_someone_elses_ticket(): void
    {
        $theirs = $this->ticketFor($this->customer('other@example.test'));

        $this->actingAs($this->customer(), 'customer')
            ->post(route('shop.support.reply', $theirs->reference), ['body' => 'Let me in'])
            ->assertNotFound();

        $this->assertSame(0, $theirs->messages()->count());
    }

    /**
     * Internal notes are for staff.
     *
     * They sit on the same thread so the order of events survives, which makes it all
     * the more important that the customer's view filters them out.
     */
    public function test_a_customer_never_sees_an_internal_note(): void
    {
        $customer = $this->customer();
        $ticket   = $this->ticketFor($customer);

        $ticket->messages()->create(['customer_id' => $customer->id, 'body' => 'Please help.']);
        $ticket->messages()->create([
            'user_id'     => $this->support()->id,
            'body'        => 'Refunded before, watch this one.',
            'is_internal' => true,
        ]);

        $this->actingAs($customer, 'customer')
            ->get(route('shop.support.show', $ticket->reference))
            ->assertOk()
            ->assertSee('Please help.')
            ->assertDontSee('watch this one');
    }

    /** Replying to a resolved ticket reopens it, rather than going unread. */
    public function test_a_customer_reply_reopens_a_resolved_ticket(): void
    {
        $customer = $this->customer();
        $ticket   = $this->ticketFor($customer, [
            'status'      => SupportTicket::STATUS_RESOLVED,
            'resolved_at' => now(),
        ]);

        $this->actingAs($customer, 'customer')
            ->post(route('shop.support.reply', $ticket->reference), ['body' => 'Still broken.']);

        $this->assertSame(SupportTicket::STATUS_OPEN, $ticket->fresh()->status);
        $this->assertNull($ticket->fresh()->resolved_at);
    }

    public function test_support_needs_a_signed_in_customer(): void
    {
        $this->get(route('shop.support'))->assertRedirect();
    }

    // ------------------------------------------------------------ the staff

    public function test_a_support_account_reaches_the_queue(): void
    {
        $this->actingAs($this->support())
            ->get(route('admin.support.index'))
            ->assertOk();
    }

    /**
     * The access limit, and the reason the role exists.
     *
     * Someone who answers customers should not also see what we pay for stock.
     */
    public function test_a_support_account_cannot_reach_the_trading_screens(): void
    {
        $support = $this->support();

        foreach (['admin.products.index', 'admin.settings.index', 'admin.marketplace.listings.index', 'admin.invoices.index'] as $route) {
            $this->actingAs($support)
                ->get(route($route))
                ->assertRedirect(route('admin.support.index'));
        }
    }

    /** An admin still reaches everything, including the queue. */
    public function test_an_admin_reaches_both(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)->get(route('admin.support.index'))->assertOk();
        $this->actingAs($admin)->get(route('admin.products.index'))->assertOk();
    }

    public function test_staff_can_reply_and_resolve(): void
    {
        $ticket = $this->ticketFor($this->customer());

        $this->actingAs($this->support())
            ->post(route('admin.support.reply', $ticket->reference), [
                'body'   => 'A replacement key is on its way.',
                'status' => SupportTicket::STATUS_RESOLVED,
            ])
            ->assertRedirect();

        $this->assertSame(SupportTicket::STATUS_RESOLVED, $ticket->fresh()->status);
        $this->assertNotNull($ticket->fresh()->resolved_at);
    }

    /**
     * A note to a colleague is not an answer.
     *
     * Letting one close a ticket would leave the customer waiting on a reply that was
     * never written, which is how a complaint becomes a chargeback.
     */
    public function test_an_internal_note_does_not_change_the_status(): void
    {
        $ticket = $this->ticketFor($this->customer());

        $this->actingAs($this->support())
            ->post(route('admin.support.reply', $ticket->reference), [
                'body'        => 'Second refund this month.',
                'is_internal' => 1,
                'status'      => SupportTicket::STATUS_RESOLVED,
            ]);

        $this->assertSame(SupportTicket::STATUS_OPEN, $ticket->fresh()->status);
    }

    public function test_a_ticket_can_be_assigned(): void
    {
        $ticket = $this->ticketFor($this->customer());
        $agent  = $this->support();

        $this->actingAs($agent)
            ->post(route('admin.support.assign', $ticket->reference), ['assigned_to' => $agent->id]);

        $this->assertSame($agent->id, $ticket->fresh()->assigned_to);
    }

    /** A shopper account is not a way into the staff queue. */
    public function test_a_customer_cannot_reach_the_staff_queue(): void
    {
        $this->actingAs($this->customer(), 'customer')
            ->get(route('admin.support.index'))
            ->assertRedirect(route('admin.login'));
    }
}
