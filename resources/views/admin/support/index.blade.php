@extends('layouts.admin')
@section('title', 'Support')
@section('content')
    <div class="main-card">
        @include('admin.partials.page-header', [
            'icon' => 'bi bi-life-preserver',
            'title' => 'Support queue',
            'subtitle' => 'Customer tickets from the storefront: questions, refunds and replacements',
        ])
    </div>

    <div class="row g-3 mt-1">
        @foreach ([['Open', 'open', $counts['open'], '#ef4444'], ['Waiting on customer', 'waiting_on_customer', $counts['waiting'], '#f59e0b'], ['Resolved', 'resolved', $counts['resolved'], '#10b981']] as [$label, $value, $count, $colour])
            <div class="col-md-4">
                <a href="{{ route('admin.support.index', ['status' => $value]) }}"
                    class="card premium-neo-card shadow-none text-decoration-none d-block p-3 {{ $status === $value ? 'border-primary' : '' }}">
                    <div class="text-muted" style="font-size:0.76rem;text-transform:uppercase;letter-spacing:0.05em;">{{ $label }}</div>
                    <div class="fw-bold" style="font-size:1.6rem;color:{{ $colour }};">{{ number_format($count) }}</div>
                </a>
            </div>
        @endforeach
    </div>

    <div class="card premium-neo-card shadow-none mt-3">
        <div class="card-body">
            <form method="GET" class="d-flex gap-2 mb-3">
                <input type="hidden" name="status" value="{{ $status }}">
                <input type="text" name="q" value="{{ request('q') }}" class="form-control form-control-sm"
                    placeholder="Reference, subject or order" style="max-width:320px;">
                <button class="btn btn-sm btn-primary">Search</button>
                <a href="{{ route('admin.support.index', ['status' => 'all']) }}" class="btn btn-sm btn-light">All tickets</a>
            </form>

            <div class="px-1 pb-2">{{ $tickets->onEachSide(1)->links() }}</div>

            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead>
                        <tr style="font-size:0.72rem;text-transform:uppercase;letter-spacing:0.4px;color:#64748b;">
                            <th class="ps-3 py-3">Reference</th>
                            <th>Customer</th>
                            <th>Subject</th>
                            <th>Type</th>
                            <th>Assigned</th>
                            <th>Opened</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($tickets as $ticket)
                            <tr @if ($ticket->isPriority()) style="background:#fef7e6;" @endif>
                                <td class="ps-3 py-3">
                                    <a class="fw-bold font-monospace" href="{{ route('admin.support.show', $ticket->reference) }}">
                                        {{ $ticket->reference }}
                                    </a>
                                    @if ($ticket->isPriority())
                                        <span class="custom-badge badge-warning ms-1">Priority</span>
                                    @endif
                                </td>
                                <td>{{ $ticket->customer?->name ?? 'Deleted account' }}</td>
                                <td>{{ \Illuminate\Support\Str::limit($ticket->subject, 54) }}</td>
                                <td><span class="custom-badge badge-pending">{{ \App\Models\SupportTicket::CATEGORIES[$ticket->category] ?? 'Question' }}</span></td>
                                <td class="text-muted" style="font-size:0.8rem;">{{ $ticket->assignee?->name ?? 'Nobody yet' }}</td>
                                <td class="text-muted" style="font-size:0.8rem;">{{ $ticket->created_at->diffForHumans() }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="text-center text-muted py-4">Nothing in this queue.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <div class="mt-3">{{ $tickets->onEachSide(1)->links() }}</div>
        </div>
    </div>
@endsection
