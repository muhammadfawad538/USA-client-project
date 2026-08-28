@extends('storefront.layout')
@section('title', 'DV Gold — DigVault')

@section('content')
    <section class="dv-container dv-section dv-narrow">
        <h1 class="dv-page-title">DV Gold</h1>

        <div class="dv-gold-summary">
            <div>
                <p class="dv-gold-figure">{{ number_format($balance) }}</p>
                <p class="dv-gold-label">points</p>
            </div>
            <div>
                <p class="dv-gold-figure">{{ number_format($value, 2) }} {{ $retailCurrency }}</p>
                <p class="dv-gold-label">worth off your next order</p>
            </div>
        </div>

        {{-- Points expire six months after they are earned, so a warning beats a
             customer arriving at checkout expecting a discount that has gone. --}}
        @if ($expiringSoon > 0)
            <div class="dv-region-warning" role="alert">
                <p class="dv-region-warning-title">Use them or lose them</p>
                <p>{{ number_format($expiringSoon) }} of your points expire within the next 30 days.</p>
            </div>
        @endif

        <div class="dv-account-card">
            <p><b>Your tier</b> {{ $standing['tier'] }}</p>
            <p><b>Points earned all time</b> {{ number_format($standing['earned']) }}</p>
            @if ($standing['next'])
                <p><b>Next tier</b> {{ $standing['next'] }}, {{ number_format($standing['needed']) }} points away</p>
            @else
                <p><b>Next tier</b> You are at the top tier.</p>
            @endif
        </div>

        <h2 class="dv-section-title">Your points</h2>

        @if ($history->isEmpty())
            <p class="dv-empty">
                You earn {{ config('loyalty.points_per_unit_spent') }} points for every
                {{ $retailCurrency }} you spend, and {{ number_format(config('loyalty.points_per_unit_value')) }}
                points is worth 1 {{ $retailCurrency }} off a future order.
            </p>
        @else
            <div class="dv-basket">
                @foreach ($history as $entry)
                    <div class="dv-basket-line dv-ticket-line">
                        <span class="dv-basket-name">
                            {{ $entry->description }}
                            <small class="dv-card-region">
                                {{ $entry->created_at->format('j M Y') }}
                                @if ($entry->type === 'earn' && $entry->expires_at)
                                    &middot; expires {{ $entry->expires_at->format('j M Y') }}
                                @endif
                            </small>
                        </span>
                        <span class="dv-basket-price">
                            {{ $entry->points > 0 ? '+' : '' }}{{ number_format($entry->points) }}
                        </span>
                    </div>
                @endforeach
            </div>
        @endif
    </section>
@endsection
