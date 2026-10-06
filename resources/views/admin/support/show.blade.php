@extends('layouts.admin')
@section('title', $ticket->reference)
@section('content')
    <div class="main-card">
        @include('admin.partials.page-header', [
            'icon' => 'bi bi-life-preserver',
            'title' => $ticket->subject,
            'subtitle' => ($ticket->isPriority() ? '⭑ PRIORITY SUPPORT · ' : '').$ticket->reference.' · '.($ticket->customer?->email ?? 'deleted account'),
        ])
    </div>

    <div class="row g-3 mt-1">
        <div class="col-lg-8">
            <div class="card premium-neo-card shadow-none">
                <div class="card-body">
                    @foreach ($messages as $message)
                        {{-- Internal notes are marked clearly. A note that reads like a
                             reply is how something meant for a colleague ends up
                             quoted to a customer. --}}
                        <div class="mb-3 p-3 rounded-3 {{ $message->is_internal ? 'bg-warning-subtle border border-warning-subtle' : 'bg-light' }}">
                            <div class="d-flex justify-content-between mb-1" style="font-size:0.74rem;color:#64748b;">
                                <span>
                                    <b>{{ $message->author() }}</b>
                                    @if ($message->is_internal)
                                        <span class="custom-badge badge-pending ms-2">Internal note</span>
                                    @endif
                                </span>
                                <span>{{ $message->created_at->diffForHumans() }}</span>
                            </div>
                            <div style="white-space:pre-wrap;font-size:0.9rem;">{{ $message->body }}</div>
                        </div>
                    @endforeach

                    <form method="POST" action="{{ route('admin.support.reply', $ticket->reference) }}">
                        @csrf
                        <textarea name="body" rows="5" class="form-control mb-2" required maxlength="4000"
                            placeholder="Reply to the customer, or leave an internal note"></textarea>

                        <div class="d-flex gap-3 align-items-center flex-wrap">
                            <label class="d-flex align-items-center gap-2" style="font-size:0.84rem;">
                                <input type="checkbox" name="is_internal" value="1"> Internal note only
                            </label>

                            <select name="status" class="form-select form-select-sm" style="max-width:210px;">
                                <option value="">Leave status unchanged</option>
                                <option value="open">Open</option>
                                <option value="waiting_on_customer">Waiting on customer</option>
                                <option value="resolved">Resolved</option>
                            </select>

                            <button class="btn btn-sm btn-primary ms-auto">Send</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-lg-4">
            <div class="card premium-neo-card shadow-none">
                <div class="card-body">
                    @if ($ticket->isPriority())
                        <p class="mb-2"><span class="custom-badge badge-warning">Priority support</span></p>
                    @endif
                    <p class="mb-2"><b>Status</b> {{ $ticket->statusLabel() }}</p>
                    <p class="mb-2"><b>Type</b> {{ \App\Models\SupportTicket::CATEGORIES[$ticket->category] ?? 'Question' }}</p>
                    <p class="mb-2"><b>Order</b> {{ $ticket->order_reference ?: 'Not given' }}</p>
                    <p class="mb-3"><b>Opened</b> {{ $ticket->created_at->format('j M Y, H:i') }}</p>

                    <form method="POST" action="{{ route('admin.support.assign', $ticket->reference) }}">
                        @csrf
                        <label class="form-label" style="font-size:0.8rem;">Assigned to</label>
                        <select name="assigned_to" class="form-select form-select-sm mb-2" onchange="this.form.submit()">
                            <option value="">Nobody yet</option>
                            @foreach ($agents as $agent)
                                <option value="{{ $agent->id }}" @selected($ticket->assigned_to === $agent->id)>{{ $agent->name }}</option>
                            @endforeach
                        </select>
                    </form>
                </div>
            </div>
        </div>
    </div>
@endsection
