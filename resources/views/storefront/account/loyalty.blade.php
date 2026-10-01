@extends('storefront.layout')
@section('title', __('DV Gold — DigVault'))

@section('content')
    <section class="dv-container dv-section dv-narrow">
        <h1 class="dv-page-title">{{ __('DV Gold') }}</h1>

        <div class="dv-gold-summary">
            <div>
                <p class="dv-gold-figure">{{ number_format($balance) }}</p>
                <p class="dv-gold-label">{{ __('points') }}</p>
            </div>
            <div>
                <p class="dv-gold-figure">{{ number_format($value, 2) }} {{ $retailCurrency }}</p>
                <p class="dv-gold-label">{{ __('worth off your next order') }}</p>
            </div>
        </div>

        {{-- Points expire six months after they are earned, so a warning beats a
             customer arriving at checkout expecting a discount that has gone. --}}
        @if ($expiringSoon > 0)
            <div class="dv-region-warning" role="alert">
                <p class="dv-region-warning-title">{{ __('Use them or lose them') }}</p>
                <p>{{ __(':count of your points expire within the next 30 days.', ['count' => number_format($expiringSoon)]) }}</p>
            </div>
        @endif

        <div class="dv-account-card">
            <p><b>{{ __('Your tier') }}</b> {{ __($standing['tier']) }}</p>
            <p><b>{{ __('Points earned all time') }}</b> {{ number_format($standing['earned']) }}</p>
            @if ($standing['next'])
                <p><b>{{ __('Next tier') }}</b> {{ __($standing['next']) }}, {{ __(':count points away', ['count' => number_format($standing['needed'])]) }}</p>
            @else
                <p><b>{{ __('Next tier') }}</b> {{ __('You are at the top tier.') }}</p>
            @endif
        </div>

        <h2 class="dv-section-title">{{ __('Redeem for store credit') }}</h2>
        <div class="dv-account-card">
            @foreach ($milestones as $points => $credit)
                <form method="POST" action="{{ route('shop.loyalty.redeem') }}" class="dv-basket-line dv-ticket-line">
                    @csrf
                    <input type="hidden" name="points" value="{{ $points }}">
                    <span class="dv-basket-name">{{ __(':points points', ['points' => number_format($points)]) }}</span>
                    <button type="submit" class="dv-form-submit" @disabled($balance < $points)>
                        {{ __('Redeem for :amount :currency', ['amount' => number_format($credit, 2), 'currency' => $retailCurrency]) }}
                    </button>
                </form>
            @endforeach
        </div>

        <h2 class="dv-section-title">{{ __('Your points') }}</h2>

        @if ($history->isEmpty())
            <p class="dv-empty">
                {{ __('You earn :perUnit points for every :currency you spend, and :perValue points is worth 1 :currency off a future order.', [
                    'perUnit'  => config('loyalty.points_per_unit_spent'),
                    'perValue' => number_format(config('loyalty.points_per_unit_value')),
                    'currency' => $retailCurrency,
                ]) }}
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
                                    &middot; {{ __('expires :date', ['date' => $entry->expires_at->format('j M Y')]) }}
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
