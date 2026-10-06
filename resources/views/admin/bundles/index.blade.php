@extends('layouts.admin')
@section('title', 'Bundles | DGVault')
@section('content')

    @if (session('status'))
        <div class="alert alert-success rounded-4 border-0">{{ session('status') }}</div>
    @endif

    <div class="card border-0 rounded-4 shadow-sm mb-4">
        <div class="card-body p-4">
            <div class="d-flex align-items-center justify-content-between mb-3">
                <h5 class="fw-bold mb-0">Promotional bundles</h5>
                <a href="{{ route('admin.bundles.create') }}" class="btn btn-sm btn-primary">Add bundle</a>
            </div>

            @if ($bundles->isEmpty())
                <p class="text-secondary mb-0">No bundles yet.</p>
            @else
                <table class="table align-middle mb-0">
                    <thead>
                        <tr class="text-secondary small text-uppercase">
                            <th>Name</th>
                            <th>Price</th>
                            <th>Products</th>
                            <th>Window</th>
                            <th>Status</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($bundles as $bundle)
                            <tr>
                                <td class="fw-bold">{{ $bundle->name }}</td>
                                <td>{{ number_format($bundle->price_amount, 2) }} {{ $bundle->currency }}</td>
                                <td>
                                    {{ $bundle->items_count }}
                                    @if ($bundle->items_count !== 3)
                                        <span class="badge bg-danger ms-1">must be 3</span>
                                    @endif
                                </td>
                                <td class="text-secondary small">
                                    @if ($bundle->starts_at || $bundle->ends_at)
                                        {{ $bundle->starts_at?->format('j M Y') ?? 'now' }}
                                        &ndash;
                                        {{ $bundle->ends_at?->format('j M Y') ?? 'ongoing' }}
                                    @else
                                        No window
                                    @endif
                                </td>
                                <td>
                                    <span class="badge {{ $bundle->isRunning() ? 'bg-success' : 'bg-secondary' }}">
                                        {{ $bundle->isRunning() ? 'Running' : ($bundle->is_active ? 'Inactive window' : 'Deactivated') }}
                                    </span>
                                </td>
                                <td class="text-end">
                                    <a href="{{ route('admin.bundles.edit', $bundle) }}" class="btn btn-sm btn-light">Edit</a>
                                    <form method="POST" action="{{ route('admin.bundles.toggle', $bundle) }}" class="d-inline">
                                        @csrf
                                        <button class="btn btn-sm btn-light">{{ $bundle->is_active ? 'Deactivate' : 'Activate' }}</button>
                                    </form>
                                    <form method="POST" action="{{ route('admin.bundles.destroy', $bundle) }}" class="d-inline"
                                        onsubmit="return confirm('Remove this bundle?');">
                                        @csrf
                                        @method('DELETE')
                                        <button class="btn btn-sm btn-outline-danger">Delete</button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </div>
    </div>
@endsection
