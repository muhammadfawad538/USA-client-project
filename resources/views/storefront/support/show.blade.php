@extends('storefront.layout')
@section('title', $ticket->reference.' — DigVault')

@section('content')
    <section class="dv-container dv-section dv-narrow">
        <h1 class="dv-page-title">{{ $ticket->subject }}</h1>

        <p class="dv-product-subtitle">
            {{ $ticket->reference }}
            &middot; {{ \App\Models\SupportTicket::CATEGORIES[$ticket->category] ?? 'Question' }}
            &middot; <span class="dv-subtitle-region">{{ $ticket->statusLabel() }}</span>
            @if ($ticket->order_reference)
                &middot; Order {{ $ticket->order_reference }}
            @endif
        </p>

        <div class="dv-thread">
            @foreach ($messages as $message)
                <div class="dv-message {{ $message->fromCustomer() ? 'dv-message-mine' : '' }}">
                    <p class="dv-message-meta">
                        {{ $message->fromCustomer() ? 'You' : 'DigVault' }}
                        &middot; {{ $message->created_at->diffForHumans() }}
                    </p>
                    <p class="dv-message-body">{{ $message->body }}</p>
                </div>
            @endforeach
        </div>

        <form method="POST" action="{{ route('shop.support.reply', $ticket->reference) }}" class="dv-form">
            @csrf
            <label for="body">Reply</label>
            <textarea id="body" name="body" rows="5" required maxlength="4000"></textarea>
            <button type="submit" class="dv-form-submit">Send reply</button>
        </form>
    </section>
@endsection
