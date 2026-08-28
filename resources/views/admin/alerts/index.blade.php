@extends('layouts.admin')
@section('title', 'Alerts | DGVault')
@section('content')
    <div class="main-card">
        @include('admin.partials.page-header', [
            'icon' => 'bi bi-exclamation-triangle',
            'title' => 'System Alerts',
            'subtitle' => 'Conditions that need an operator: failed orders, stock gaps, low wallets, supplier outages.',
        ])
    </div>

    <div class="container-fluid px-5 py-3">

        @php
            $cards = [
                ['label' => 'Needs Attention', 'value' => $criticalCount, 'color' => '#ef4444', 'icon' => 'bi-exclamation-octagon', 'key' => 'active'],
                ['label' => 'Open',            'value' => $openCount,     'color' => '#f59e0b', 'icon' => 'bi-bell',                'key' => 'open'],
                ['label' => 'Resolved',        'value' => $resolvedCount, 'color' => '#10b981', 'icon' => 'bi-check2-circle',       'key' => 'resolved'],
            ];
        @endphp
        <div class="row g-3 mb-4">
            @foreach ($cards as $card)
                <div class="col-12 col-md-4">
                    <a href="{{ route('admin.alerts.index', ['status' => $card['key']]) }}" class="text-decoration-none">
                        <div class="card premium-neo-card h-100 shadow-none {{ $status === $card['key'] ? 'border-primary' : '' }}">
                            <div class="card-body p-4 d-flex align-items-center gap-3">
                                <div class="d-flex align-items-center justify-content-center"
                                    style="width:46px;height:46px;border-radius:12px;background:{{ $card['color'] }}14;">
                                    <i class="bi {{ $card['icon'] }}" style="color:{{ $card['color'] }};font-size:1.2rem;"></i>
                                </div>
                                <div>
                                    <div style="font-size:1.5rem;font-weight:800;color:#0f172a;line-height:1;">
                                        {{ number_format($card['value']) }}</div>
                                    <div class="text-muted" style="font-size:0.78rem;font-weight:600;">{{ $card['label'] }}</div>
                                </div>
                            </div>
                        </div>
                    </a>
                </div>
            @endforeach
        </div>

        <div class="card premium-neo-card shadow-none">
            <div class="card-body p-0">
                <div class="px-3 pt-3 mb-1">{{ $alerts->onEachSide(1)->links() }}</div>
                <div class="table-responsive">
                    <table class="table align-middle mb-0">
                        <thead>
                            <tr style="font-size:0.72rem;text-transform:uppercase;letter-spacing:0.4px;color:#64748b;">
                                <th class="ps-4 py-3">Severity</th>
                                <th class="py-3">Alert</th>
                                <th class="py-3 text-center">Seen</th>
                                <th class="py-3">Last Seen</th>
                                <th class="py-3 text-end pe-4">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($alerts as $alert)
                                @php
                                    $sev = [
                                        'critical' => ['#ef4444', 'Critical'],
                                        'warning'  => ['#f59e0b', 'Warning'],
                                        'info'     => ['#3b82f6', 'Info'],
                                    ][$alert->severity] ?? ['#64748b', ucfirst($alert->severity)];
                                @endphp
                                <tr>
                                    <td class="ps-4 py-3">
                                        <span class="badge"
                                            style="background:{{ $sev[0] }}18;color:{{ $sev[0] }};font-weight:700;">
                                            {{ $sev[1] }}
                                        </span>
                                        @if ($alert->status === \App\Models\AdminAlert::STATUS_ACKNOWLEDGED)
                                            <div style="font-size:0.68rem;color:#94a3b8;margin-top:4px;">
                                                ack. {{ $alert->acknowledged_by }}
                                            </div>
                                        @endif
                                    </td>
                                    <td class="py-3">
                                        <div class="fw-bold text-dark" style="font-size:0.86rem;">{{ $alert->title }}</div>
                                        <div class="text-muted" style="font-size:0.78rem;max-width:560px;">
                                            {{ $alert->message }}</div>
                                    </td>
                                    <td class="py-3 text-center">
                                        <span class="fw-bold" style="font-size:0.85rem;">{{ $alert->occurrences }}&times;</span>
                                    </td>
                                    <td class="py-3">
                                        <div style="font-size:0.78rem;color:#64748b;">
                                            {{ $alert->last_seen_at?->diffForHumans() ?? '—' }}</div>
                                    </td>
                                    <td class="py-3 text-end pe-4">
                                        @if ($alert->status !== \App\Models\AdminAlert::STATUS_RESOLVED)
                                            @if ($alert->status === \App\Models\AdminAlert::STATUS_OPEN)
                                                <button class="btn btn-sm btn-outline-secondary btn-ack"
                                                    data-alert-id="{{ $alert->id }}">Acknowledge</button>
                                            @endif
                                            <button class="btn btn-sm btn-primary btn-resolve"
                                                data-alert-id="{{ $alert->id }}">Resolve</button>
                                        @else
                                            <span class="text-muted" style="font-size:0.78rem;">
                                                resolved {{ $alert->resolved_at?->diffForHumans() }}
                                            </span>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="5" class="text-center py-5">
                                        <i class="bi bi-check2-circle d-block mb-2" style="font-size:2rem;color:#10b981;"></i>
                                        <div class="fw-bold text-dark">Nothing needs attention</div>
                                        <div class="text-muted" style="font-size:0.82rem;">
                                            No open alerts. Orders, stock and wallets are all healthy.
                                        </div>
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="mt-3">{{ $alerts->onEachSide(1)->links() }}</div>
    </div>
@endsection

@push('scripts')
    <script>
        (function () {
            const csrf = @json(csrf_token());
            const routes = {
                ack: @json(route('admin.alerts.acknowledge')),
                resolve: @json(route('admin.alerts.resolve')),
            };

            function post(url, alertId, btn) {
                btn.disabled = true;
                fetch(url, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrf,
                        'Accept': 'application/json',
                    },
                    body: JSON.stringify({ alert_id: alertId }),
                })
                    .then(r => r.json())
                    .then(res => { if (res.status) location.reload(); else btn.disabled = false; })
                    .catch(() => { btn.disabled = false; });
            }

            document.querySelectorAll('.btn-ack').forEach(b =>
                b.addEventListener('click', () => post(routes.ack, parseInt(b.dataset.alertId, 10), b)));

            document.querySelectorAll('.btn-resolve').forEach(b =>
                b.addEventListener('click', () => post(routes.resolve, parseInt(b.dataset.alertId, 10), b)));
        })();
    </script>
@endpush
