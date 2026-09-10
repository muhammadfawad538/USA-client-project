<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One message on a ticket.
 *
 * Either a customer wrote it or a member of staff did, and internal notes are staff
 * messages the customer never sees. They live on the same thread rather than in a
 * separate table so the order of events survives — a note written between two replies
 * belongs between them.
 */
class SupportTicketMessage extends Model
{
    protected $fillable = ['support_ticket_id', 'customer_id', 'user_id', 'agent_name', 'body', 'is_internal'];

    protected $casts = ['is_internal' => 'boolean'];

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(SupportTicket::class, 'support_ticket_id');
    }

    public function author(): string
    {
        if ($this->customer_id) {
            return $this->relationLoaded('customer')
                ? (string) $this->customer?->name
                : (string) Customer::find($this->customer_id)?->name;
        }

        if ($this->agent_name) {
            return $this->agent_name;
        }

        return $this->user_id ? (string) User::find($this->user_id)?->name : 'DigVault';
    }

    public function fromCustomer(): bool
    {
        return $this->customer_id !== null;
    }
}
