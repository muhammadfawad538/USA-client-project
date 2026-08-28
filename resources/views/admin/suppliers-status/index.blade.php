@extends('layouts.admin')
@section('title', 'Supplier Integrations | DGVault')
@section('content')
    <div class="main-card">
        @include('admin.partials.page-header', [
            'icon' => 'bi bi-plug',
            'title' => 'Supplier Integrations',
            'subtitle' => 'Connection status, environment and catalog coverage for every supplier.',
        ])
    </div>

    <div class="container-fluid px-5 py-3">

        {{-- The safety posture, stated plainly. Someone testing suppliers should be
             able to see at a glance whether this environment can spend money. --}}
        <div class="alert d-flex align-items-start gap-3 mb-4"
            style="background: {{ $ordersLocked ? 'rgba(16,185,129,0.06)' : 'rgba(239,68,68,0.07)' }}; border: 1px solid {{ $ordersLocked ? 'rgba(16,185,129,0.2)' : 'rgba(239,68,68,0.25)' }}; border-radius: 12px;">
            <i class="bi {{ $ordersLocked ? 'bi-shield-check' : 'bi-exclamation-octagon-fill' }}"
                style="color: {{ $ordersLocked ? '#10b981' : '#ef4444' }}; font-size: 1.1rem;"></i>
            <div style="font-size: 0.85rem; line-height: 1.55;">
                @if ($ordersLocked)
                    <strong>Purchases are disabled in this environment.</strong> Nothing on this page can spend money —
                    connection tests only read balances.
                    {{ $writesLocked ? 'Storefront changes are disabled too.' : '' }}
                @else
                    <strong>Purchases are ENABLED in this environment.</strong> Supplier orders placed here will spend
                    real money.
                @endif
            </div>
        </div>

        <div class="row g-4">
            @foreach ($suppliers as $s)
                @php
                    $isSandbox = $s['sandbox'];
                    $stateColor = !$s['configured'] ? '#94a3b8' : ($isSandbox === false ? '#f59e0b' : '#10b981');
                @endphp
                <div class="col-12 col-md-6 col-xl-4">
                    <div class="card premium-neo-card h-100 shadow-none">
                        <div class="card-body p-4 d-flex flex-column">

                            <div class="d-flex align-items-start justify-content-between mb-3">
                                <div>
                                    <h6 class="fw-bold text-dark mb-1" style="font-size: 1rem;">{{ $s['name'] }}</h6>
                                    <div class="text-muted" style="font-size: 0.72rem;">{{ $s['key'] }}</div>
                                </div>
                                <span class="badge"
                                    style="background: {{ $stateColor }}18; color: {{ $stateColor }}; font-weight: 700;">
                                    @if (!$s['configured'])
                                        No credentials
                                    @elseif ($isSandbox === true)
                                        Sandbox
                                    @elseif ($isSandbox === false)
                                        LIVE
                                    @else
                                        Configured
                                    @endif
                                </span>
                            </div>

                            @if ($s['configured'] && $isSandbox === false)
                                <div class="mb-3 px-3 py-2"
                                    style="background: rgba(245,158,11,0.08); border: 1px solid rgba(245,158,11,0.22); border-radius: 8px; font-size: 0.75rem;">
                                    <i class="bi bi-exclamation-triangle me-1" style="color:#f59e0b;"></i>
                                    Pointed at the live environment. Any order placed here is real.
                                </div>
                            @endif

                            <div class="row g-2 mb-3">
                                {{-- Offers, then products. One product can carry several offers when more
                                     than one merchant lists it, so the two never match and the
                                     screen says which is which. --}}
                                @foreach ([['Offers', $s['offers'], '#6366f1'], ['Products', $s['products'], '#8b5cf6'], ['In stock', $s['in_stock'], '#10b981'], ['Paused', $s['paused'], '#ef4444']] as [$label, $value, $colour])
                                    <div class="col-4">
                                        <div class="px-2 py-2 text-center"
                                            style="background: {{ $colour }}0d; border-radius: 8px;">
                                            <div class="fw-bold"
                                                style="font-size: 1.1rem; color: {{ $colour }}; line-height: 1;">
                                                {{ number_format($value) }}</div>
                                            <div class="text-muted" style="font-size: 0.68rem; font-weight: 600;">
                                                {{ $label }}</div>
                                        </div>
                                    </div>
                                @endforeach
                            </div>

                            <div class="mb-3" style="font-size: 0.78rem;">
                                <span class="text-muted">Last catalog sync:</span>
                                @if ($s['last_sync'])
                                    <span
                                        class="fw-semibold {{ $s['last_status'] === 'success' ? 'text-success' : 'text-danger' }}">
                                        {{ \Illuminate\Support\Carbon::parse($s['last_sync'])->diffForHumans() }}
                                    </span>
                                    @if ($s['last_message'])
                                        <div class="text-muted" style="font-size: 0.72rem;">{{ $s['last_message'] }}
                                        </div>
                                    @endif
                                @else
                                    <span class="text-muted">never</span>
                                @endif
                            </div>

                            <div class="mt-auto pt-3 border-top" style="border-color: #f1f5f9 !important;">
                                <button class="btn btn-sm btn-outline-primary w-100 btn-test"
                                    data-supplier="{{ $s['key'] }}" {{ $s['configured'] ? '' : 'disabled' }}>
                                    <i class="bi bi-broadcast me-1"></i> Test Connection
                                </button>
                                <div class="mt-2 test-result" data-for="{{ $s['key'] }}"
                                    style="font-size: 0.76rem; display: none;"></div>
                            </div>

                        </div>
                    </div>
                </div>
            @endforeach
        </div>

        <div class="text-muted mt-4" style="font-size: 0.78rem;">
            Test Connection reads the supplier's account balance. It changes nothing and cannot place an order.
        </div>
    </div>
@endsection

@push('scripts')
    <script>
        (function () {
            const csrf = @json(csrf_token());
            const url = @json(route('admin.suppliers.status.test'));

            document.querySelectorAll('.btn-test').forEach(btn => {
                btn.addEventListener('click', () => {
                    const key = btn.dataset.supplier;
                    const out = document.querySelector(`.test-result[data-for="${key}"]`);

                    btn.disabled = true;
                    btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Testing…';
                    out.style.display = 'none';

                    fetch(url, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': csrf,
                            'Accept': 'application/json',
                        },
                        body: JSON.stringify({ supplier: key }),
                    })
                        .then(r => r.json())
                        .then(res => {
                            out.style.display = 'block';
                            out.style.color = res.status ? '#10b981' : '#ef4444';
                            out.textContent = res.message;
                        })
                        .catch(() => {
                            out.style.display = 'block';
                            out.style.color = '#ef4444';
                            out.textContent = 'The test could not be run.';
                        })
                        .finally(() => {
                            btn.disabled = false;
                            btn.innerHTML = '<i class="bi bi-broadcast me-1"></i> Test Connection';
                        });
                });
            });
        })();
    </script>
@endpush
