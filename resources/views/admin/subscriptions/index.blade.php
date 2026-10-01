@extends('layouts.admin')
@section('title', 'Subscriptions | DGVault')
@section('content')

    <div class="card border-0 rounded-4 shadow-sm mb-4">
        <div class="card-body p-4">
            <h5 class="fw-bold mb-3">Vault subscriptions</h5>

            <form method="GET" class="d-flex gap-2 mb-3">
                <select name="status" class="form-select form-select-sm" style="max-width:180px;" onchange="this.form.submit()">
                    <option value="all" {{ $status === 'all' ? 'selected' : '' }}>All statuses</option>
                    <option value="active" {{ $status === 'active' ? 'selected' : '' }}>Active</option>
                    <option value="cancelled" {{ $status === 'cancelled' ? 'selected' : '' }}>Cancelled</option>
                    <option value="expired" {{ $status === 'expired' ? 'selected' : '' }}>Expired</option>
                </select>
                <select name="tier" class="form-select form-select-sm" style="max-width:180px;" onchange="this.form.submit()">
                    <option value="all" {{ $tier === 'all' ? 'selected' : '' }}>All tiers</option>
                    @foreach ($tiers as $key => $config)
                        <option value="{{ $key }}" {{ $tier === $key ? 'selected' : '' }}>{{ $config['name'] }}</option>
                    @endforeach
                </select>
            </form>

            @if ($subscriptions->isEmpty())
                <p class="text-secondary mb-0">No subscriptions match.</p>
            @else
                <table class="table align-middle mb-0">
                    <thead>
                        <tr class="text-secondary small text-uppercase">
                            <th>Customer</th>
                            <th>Tier</th>
                            <th>Status</th>
                            <th>Period</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($subscriptions as $subscription)
                            <tr>
                                <td>{{ $subscription->customer?->name ?? 'Deleted account' }}</td>
                                <td>{{ $tiers[$subscription->tier]['name'] ?? ucfirst($subscription->tier) }}</td>
                                <td>
                                    <span class="badge {{ match ($subscription->status) {
                                        'active' => 'bg-success',
                                        'cancelled' => 'bg-warning text-dark',
                                        default => 'bg-secondary',
                                    } }}">{{ ucfirst($subscription->status) }}</span>
                                </td>
                                <td class="text-secondary small">
                                    {{ $subscription->current_period_starts_at->format('j M Y') }}
                                    &ndash;
                                    {{ $subscription->current_period_ends_at?->format('j M Y') ?? 'ongoing' }}
                                </td>
                                <td class="text-end">
                                    <a href="{{ route('admin.subscriptions.show', $subscription) }}" class="btn btn-sm btn-light">View</a>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                <div class="mt-3">{{ $subscriptions->onEachSide(1)->links() }}</div>
            @endif
        </div>
    </div>
@endsection
