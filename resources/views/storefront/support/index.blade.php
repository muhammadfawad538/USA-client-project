@extends('storefront.layout')
@section('title', __('Support — DigVault'))

@section('content')
    <section class="dv-container dv-section dv-narrow">
        <h1 class="dv-page-title">{{ __('Support') }}</h1>

        <p><a class="dv-form-submit" href="{{ route('shop.support.create') }}">{{ __('Open a ticket') }}</a></p>

        @if ($tickets->isEmpty())
            <p class="dv-empty">{{ __('No tickets yet. If something goes wrong with an order, open one and we will pick it up.') }}</p>
        @else
            <div class="dv-basket">
                @foreach ($tickets as $ticket)
                    <a class="dv-basket-line dv-ticket-line" href="{{ route('shop.support.show', $ticket->reference) }}">
                        <span class="dv-basket-name">
                            {{ $ticket->subject }}
                            <small class="dv-card-region">{{ $ticket->reference }}</small>
                        </span>
                        <span class="dv-badge {{ $ticket->isResolved() ? 'dv-badge-global' : 'dv-badge-region' }}">
                            {{ $ticket->statusLabel() }}
                        </span>
                    </a>
                @endforeach
            </div>
        @endif
    </section>
@endsection
