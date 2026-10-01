@extends('layouts.admin')
@section('title', 'Store credit | DGVault')
@section('content')

    @if (session('status'))
        <div class="alert alert-success rounded-4 border-0">{{ session('status') }}</div>
    @endif

    @if ($errors->any())
        <div class="alert alert-danger rounded-4 border-0">{{ $errors->first() }}</div>
    @endif

    <div class="card border-0 rounded-4 shadow-sm mb-4">
        <div class="card-body p-4">
            <h5 class="fw-bold mb-1">{{ $customer->name }}'s store credit</h5>
            <p class="text-secondary small mb-3">{{ $customer->email }}</p>
            <p class="fs-4 fw-bold mb-0">{{ number_format($balance, 2) }} {{ $currency }}</p>
        </div>
    </div>

    <div class="card border-0 rounded-4 shadow-sm mb-4">
        <div class="card-body p-4">
            <h6 class="fw-bold mb-3">Grant credit</h6>

            <form method="POST" action="{{ route('admin.customers.credits.grant', $customer) }}" class="row g-3">
                @csrf
                <div class="col-md-3">
                    <label class="form-label text-secondary small">Amount</label>
                    <input type="number" step="0.01" min="0.01" name="amount" class="form-control" required>
                </div>
                <div class="col-md-3">
                    <label class="form-label text-secondary small">Currency</label>
                    <input type="text" name="currency" class="form-control" maxlength="3" value="{{ $currency }}" required>
                </div>
                <div class="col-md-3">
                    <label class="form-label text-secondary small">Expires after (months, optional)</label>
                    <input type="number" min="1" max="36" name="expiry_months" class="form-control">
                </div>
                <div class="col-md-3 d-flex align-items-end">
                    <button class="btn btn-primary w-100">Grant</button>
                </div>
            </form>
        </div>
    </div>

    <div class="card border-0 rounded-4 shadow-sm mb-4">
        <div class="card-body p-4">
            <h6 class="fw-bold mb-3">Ledger</h6>

            @if ($grants->isEmpty())
                <p class="text-secondary mb-0">No grants yet.</p>
            @else
                <table class="table align-middle mb-0">
                    <thead>
                        <tr class="text-secondary small text-uppercase">
                            <th>Date</th>
                            <th>Source</th>
                            <th>Amount</th>
                            <th>Remaining</th>
                            <th>Expires</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($grants as $grant)
                            <tr>
                                <td>{{ $grant->created_at->format('j M Y') }}</td>
                                <td>{{ $grant->source }}</td>
                                <td>{{ number_format($grant->amount, 2) }} {{ $grant->currency }}</td>
                                <td>{{ number_format($grant->amount_remaining, 2) }}</td>
                                <td>{{ $grant->expires_at?->format('j M Y') ?? 'Never' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </div>
    </div>
@endsection
