@extends('layouts.admin')
@section('title', 'DV Gold | DGVault')
@section('content')

    @if (session('status'))
        <div class="alert alert-success rounded-4 border-0">{{ session('status') }}</div>
    @endif

    @if ($errors->any())
        <div class="alert alert-danger rounded-4 border-0">{{ $errors->first() }}</div>
    @endif

    <div class="card border-0 rounded-4 shadow-sm mb-4">
        <div class="card-body p-4">
            <h5 class="fw-bold mb-1">{{ $customer->name }}'s DV Gold</h5>
            <p class="text-secondary small mb-3">{{ $customer->email }}</p>
            <p class="fs-4 fw-bold mb-0">{{ number_format($balance) }} points</p>
        </div>
    </div>

    <div class="card border-0 rounded-4 shadow-sm mb-4">
        <div class="card-body p-4">
            <h6 class="fw-bold mb-3">Manual adjustment</h6>

            <form method="POST" action="{{ route('admin.customers.loyalty.adjust', $customer) }}" class="row g-3">
                @csrf
                <div class="col-md-3">
                    <label class="form-label text-secondary small">Points (negative to deduct)</label>
                    <input type="number" name="points" class="form-control" required>
                </div>
                <div class="col-md-6">
                    <label class="form-label text-secondary small">Reason</label>
                    <input type="text" name="description" class="form-control" maxlength="255" required>
                </div>
                <div class="col-md-3 d-flex align-items-end">
                    <button class="btn btn-primary w-100">Adjust</button>
                </div>
            </form>
        </div>
    </div>

    <div class="card border-0 rounded-4 shadow-sm mb-4">
        <div class="card-body p-4">
            <h6 class="fw-bold mb-3">Ledger</h6>

            @if ($history->isEmpty())
                <p class="text-secondary mb-0">No activity yet.</p>
            @else
                <table class="table align-middle mb-0">
                    <thead>
                        <tr class="text-secondary small text-uppercase">
                            <th>Date</th>
                            <th>Type</th>
                            <th>Points</th>
                            <th>Description</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($history as $entry)
                            <tr>
                                <td>{{ $entry->created_at->format('j M Y') }}</td>
                                <td>{{ ucfirst($entry->type) }}</td>
                                <td>{{ $entry->points > 0 ? '+' : '' }}{{ number_format($entry->points) }}</td>
                                <td>{{ $entry->description }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </div>
    </div>
@endsection
