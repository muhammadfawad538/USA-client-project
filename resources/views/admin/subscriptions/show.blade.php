@extends('layouts.admin')
@section('title', 'Subscription | DGVault')
@section('content')

    <div class="card border-0 rounded-4 shadow-sm mb-4">
        <div class="card-body p-4">
            <h5 class="fw-bold mb-3">
                {{ $subscription->customer?->name ?? 'Deleted account' }}
                &mdash; {{ $perks['name'] ?? ucfirst($subscription->tier) }}
            </h5>

            <dl class="row mb-0">
                <dt class="col-sm-3 text-secondary small">Customer</dt>
                <dd class="col-sm-9">{{ $subscription->customer?->name }} ({{ $subscription->customer?->email }})</dd>

                <dt class="col-sm-3 text-secondary small">Status</dt>
                <dd class="col-sm-9">
                    <span class="badge {{ match ($subscription->status) {
                        'active' => 'bg-success',
                        'cancelled' => 'bg-warning text-dark',
                        default => 'bg-secondary',
                    } }}">{{ ucfirst($subscription->status) }}</span>
                    @if ($subscription->cancelled_at)
                        <span class="text-secondary small">cancelled {{ $subscription->cancelled_at->format('j M Y') }}</span>
                    @endif
                </dd>

                <dt class="col-sm-3 text-secondary small">Current period</dt>
                <dd class="col-sm-9">
                    {{ $subscription->current_period_starts_at->format('j M Y') }}
                    &ndash;
                    {{ $subscription->current_period_ends_at?->format('j M Y') ?? 'ongoing' }}
                </dd>

                <dt class="col-sm-3 text-secondary small">Price</dt>
                <dd class="col-sm-9">{{ number_format($subscription->price_amount, 2) }} {{ $subscription->currency }}</dd>
            </dl>

            @if ($subscription->customer)
                <div class="mt-3">
                    <a href="{{ route('admin.customers.credits', $subscription->customer) }}" class="btn btn-sm btn-light">Store credit</a>
                    <a href="{{ route('admin.customers.loyalty', $subscription->customer) }}" class="btn btn-sm btn-light">DV Gold</a>
                </div>
            @endif
        </div>
    </div>

    <div class="card border-0 rounded-4 shadow-sm mb-4">
        <div class="card-body p-4">
            <h6 class="fw-bold mb-3">Gift-card perk claims</h6>

            @if ($subscription->perkClaims->isEmpty())
                <p class="text-secondary mb-0">Nothing claimed yet.</p>
            @else
                <table class="table align-middle mb-0">
                    <thead>
                        <tr class="text-secondary small text-uppercase">
                            <th>Claimed</th>
                            <th>Perk</th>
                            <th>Gift card</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($subscription->perkClaims as $claim)
                            <tr>
                                <td>{{ $claim->claimed_at->format('j M Y') }}</td>
                                <td>{{ $claim->perk_type }}</td>
                                <td>
                                    @if ($claim->giftCard)
                                        {{ number_format($claim->giftCard->initial_balance, 2) }} {{ $claim->giftCard->currency }}
                                        ({{ $claim->giftCard->maskedCode() }})
                                        @if ($claim->giftCard->recipient_email)
                                            &mdash; sent to {{ $claim->giftCard->recipient_email }}
                                        @endif
                                    @else
                                        Removed
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </div>
    </div>

    <div class="card border-0 rounded-4 shadow-sm mb-4">
        <div class="card-body p-4">
            <h6 class="fw-bold mb-3">Store credit granted on this subscription</h6>

            @if ($subscription->storeCredits->isEmpty())
                <p class="text-secondary mb-0">None granted yet.</p>
            @else
                <ul class="mb-0">
                    @foreach ($subscription->storeCredits as $credit)
                        <li>
                            {{ number_format($credit->amount, 2) }} {{ $credit->currency }}
                            ({{ $credit->source }}) &mdash;
                            {{ number_format($credit->amount_remaining, 2) }} remaining
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    </div>
@endsection
