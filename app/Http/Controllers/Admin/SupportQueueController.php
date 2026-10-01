<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Subscription;
use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The support queue.
 *
 * The one screen a support account can open, and the client's reason for the role:
 * staff who answer customers should not also be able to see what we pay suppliers.
 * Nothing here reads a cost, a supplier or a credential.
 */
class SupportQueueController extends Controller
{
    public function index(Request $request): View
    {
        $status        = $request->query('status', SupportTicket::STATUS_OPEN);
        $hasPriorityTiers = $this->priorityTiers() !== [];

        $tickets = SupportTicket::query()
            ->with(['customer', 'assignee'])
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($request->filled('q'), function ($q) use ($request) {
                $term = $request->query('q');
                $q->where(function ($inner) use ($term) {
                    $inner->where('reference', 'like', '%'.$term.'%')
                        ->orWhere('subject', 'like', '%'.$term.'%')
                        ->orWhere('order_reference', 'like', '%'.$term.'%');
                });
            })
            // Priority tickets first, newest first within each group. Skipped
            // entirely if no tier currently carries priority support, so the
            // query never does pointless subquery work for a misconfigured or
            // empty tier list.
            ->when($hasPriorityTiers, fn ($q) => $q->addSelect(['is_priority' => $this->priorityTicketSubquery()])->orderByDesc('is_priority'))
            ->latest()
            ->paginate(25)
            ->withQueryString();

        return view('admin.support.index', [
            'tickets' => $tickets,
            'status'  => $status,
            'counts'  => [
                'open'     => SupportTicket::where('status', SupportTicket::STATUS_OPEN)->count(),
                'waiting'  => SupportTicket::where('status', SupportTicket::STATUS_WAITING)->count(),
                'resolved' => SupportTicket::where('status', SupportTicket::STATUS_RESOLVED)->count(),
            ],
        ]);
    }

    /**
     * The tiers that currently carry priority support, read from config rather
     * than hardcoded -- stays correct if the client's tier perks ever change
     * without this needing a matching code change.
     *
     * @return list<string>
     */
    private function priorityTiers(): array
    {
        return collect(config('subscriptions.tiers', []))
            ->filter(fn (array $tier) => $tier['priority_support'] ?? false)
            ->keys()
            ->all();
    }

    /**
     * A correlated subquery counting whether a ticket's customer currently holds
     * a priority-tier subscription -- the exact same active/tier condition
     * Customer::hasPrioritySupport() already uses, expressed at the database
     * level so the queue can be ordered by it. Never a stored/denormalized flag:
     * a cancelled or expired subscription drops out of this count the moment its
     * status or period says so, the same way hasPrioritySupport() already reads
     * it live.
     */
    private function priorityTicketSubquery(): \Illuminate\Database\Eloquent\Builder
    {
        return Subscription::query()
            ->selectRaw('count(*)')
            ->whereColumn('subscriptions.customer_id', 'support_tickets.customer_id')
            ->where('status', Subscription::STATUS_ACTIVE)
            ->where(fn ($q) => $q->whereNull('current_period_ends_at')->orWhere('current_period_ends_at', '>', now()))
            ->whereIn('tier', $this->priorityTiers());
    }

    public function show(string $reference): View
    {
        $ticket = SupportTicket::with(['customer', 'assignee'])->where('reference', $reference)->firstOrFail();

        return view('admin.support.show', [
            'ticket'   => $ticket,
            // Staff see the whole thread, internal notes included.
            'messages' => $ticket->messages()->oldest()->get(),
            'agents'   => User::whereIn('role', [User::ROLE_ADMIN, User::ROLE_SUPPORT])->orderBy('name')->get(),
        ]);
    }

    public function reply(Request $request, string $reference): RedirectResponse
    {
        $validated = $request->validate([
            'body'        => 'required|string|max:4000',
            'is_internal' => 'nullable|boolean',
            'status'      => 'nullable|in:open,waiting_on_customer,resolved',
        ]);

        $ticket   = SupportTicket::where('reference', $reference)->firstOrFail();
        $internal = (bool) ($validated['is_internal'] ?? false);

        $ticket->messages()->create([
            'user_id'     => $request->user()->id,
            'body'        => $validated['body'],
            'is_internal' => $internal,
        ]);

        // An internal note is not an answer, so it never moves the ticket on by
        // itself. Otherwise a note to a colleague would read to the customer as a
        // reply that never came.
        if (! $internal && ! empty($validated['status'])) {
            $ticket->update([
                'status'      => $validated['status'],
                'resolved_at' => $validated['status'] === SupportTicket::STATUS_RESOLVED ? now() : null,
            ]);
        }

        return back()->with('success', $internal ? 'Note added.' : 'Reply sent.');
    }

    public function assign(Request $request, string $reference): RedirectResponse
    {
        $validated = $request->validate(['assigned_to' => 'nullable|exists:users,id']);

        SupportTicket::where('reference', $reference)->firstOrFail()
            ->update(['assigned_to' => $validated['assigned_to'] ?: null]);

        return back()->with('success', 'Assignment updated.');
    }
}
