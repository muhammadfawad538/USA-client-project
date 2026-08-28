@extends('layouts.admin')
@section('title', 'Order Details')
@section('content')
    <div class="main-card">
        @include('admin.partials.page-header', [
            'icon' => 'bi bi-receipt',
            'title' => 'Order Details',
            'subtitle' => 'Relograde Order Registry',
            'show_back' => true,
            'back_url' => route('admin.orders.index'),
        ])
    </div>

    <div class="ultimate-workspace p-4 p-md-5 border border-light-subtle shadow-sm mt-3">
        <div class="card-body p-0">

            <div class="row g-5">
                <div class="col-lg-7 panel-divider">
                    <div class="mb-5">
                        <div class="saas-label">Transaction Reference</div>
                        <h1 class="fw-bold text-dark mb-4" style="font-size: 30px; letter-spacing: -0.02em;">
                            {{ $order->trx }}
                        </h1>

                        <div class="d-flex flex-wrap gap-2">

                            <div class="modern-pill">
                                <span class="dot-glow dot-glow-success"></span>
                                {{ strtoupper($order->state) }}
                            </div>

                            <div class="modern-pill">
                                <span
                                    class="dot-glow {{ $order->payment_status == 'paid' ? 'dot-glow-success' : 'dot-glow-danger' }}"></span>
                                {{ strtoupper($order->payment_status) }}
                            </div>

                            <div class="modern-pill">
                                <span
                                    class="dot-glow
                                    @if ($order->order_status == 'finished') dot-glow-success
                                    @elseif($order->order_status == 'pending') dot-glow-warning
                                    @else dot-glow-danger @endif">
                                </span>
                                {{ strtoupper($order->order_status) }}
                            </div>
                        </div>
                    </div>

                    <div class="pt-4 border-top border-light-subtle mb-5">
                        <div class="saas-label mb-3">Order Items</div>
                        <div class="table-responsive">
                            <table class="table table-hover mb-0">
                                <thead>
                                    <tr>
                                        <th>Product</th>
                                        <th>Qty</th>
                                        <th>Value</th>
                                        <th>Completed</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($order->items as $item)
                                        <tr>
                                            <td>
                                                <strong>{{ $item->product_name }}</strong>
                                                <br>
                                                <small class="text-muted">{{ $item->product_slug }}</small>
                                            </td>
                                            <td>{{ $item->amount }}</td>
                                            <td>
                                                {{ strtoupper($item->face_value_currency) }}
                                                {{ number_format($item->face_value_amount, 2) }}
                                            </td>
                                            <td>
                                                {{ $item->lines_completed }} / {{ $item->amount }}
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <div class="pt-4 border-top border-light-subtle">
                        <div class="saas-label mb-3">Voucher Codes</div>
                        @foreach ($order->items as $item)
                            @foreach ($item->lines as $line)
                                <div class="border rounded p-3 mb-3">
                                    <div class="row g-3">
                                        <div class="col-md-4">
                                            <div class="saas-label" style="font-size: 10px;">Tag</div>
                                            <div class="fw-semibold text-dark fs-6">{{ $line->tag }}</div>
                                        </div>
                                        <div class="col-md-4">
                                            <div class="saas-label" style="font-size: 10px;">Status</div>
                                            <div class="fw-semibold text-dark fs-6">{{ $line->status }}</div>
                                        </div>
                                        <div class="col-md-4">
                                            <div class="saas-label" style="font-size: 10px;">Expiry</div>
                                            <div class="fw-semibold text-dark fs-6">{{ $line->voucher_expiry }}</div>
                                        </div>
                                    </div>

                                    @if ($line->voucher_code)
                                        <hr class="my-3">
                                        <div class="saas-label" style="font-size: 10px;">Voucher Code</div>
                                        <div class="text-success fw-bold fs-6">{{ $line->voucher_code }}</div>
                                    @endif

                                    @if ($line->voucher_serial)
                                        <div class="mt-2">
                                            <div class="saas-label" style="font-size: 10px;">Serial</div>
                                            <div class="fw-semibold text-dark">{{ $line->voucher_serial }}</div>
                                        </div>
                                    @endif

                                    @if ($line->token)
                                        <div class="mt-2">
                                            <div class="saas-label" style="font-size: 10px;">Token</div>
                                            <div class="fw-semibold text-dark">{{ $line->token }}</div>
                                        </div>
                                    @endif
                                </div>
                            @endforeach
                        @endforeach
                    </div>
                </div>

                <div class="col-lg-5 ps-lg-5">
                    <div class="mb-5">
                        <div class="saas-label"><i class="bi bi-lightning border-0 p-0 text-primary"></i> Order Value
                        </div>
                        <div class="mt-2">
                            <div class="price-vault">
                                <span class="vault-currency">{{ strtoupper($order->price_currency) }}</span>
                                <span class="vault-amount">{{ number_format($order->price_incl_vat, 2) }}</span>
                            </div>
                        </div>
                        <div class="d-flex gap-4 mt-3">
                            <div>
                                <div class="saas-label" style="font-size: 10px;">Price</div>
                                <div class="fw-semibold text-dark">
                                    {{ strtoupper($order->price_currency) }}
                                    {{ number_format($order->price_amount, 2) }}
                                </div>
                            </div>
                            <div>
                                <div class="saas-label" style="font-size: 10px;">VAT</div>
                                <div class="fw-semibold text-dark">{{ number_format($order->price_vat, 2) }}</div>
                            </div>
                            @if ($order->reference)
                                <div>
                                    <div class="saas-label" style="font-size: 10px;">Reference</div>
                                    <div class="fw-semibold text-dark">{{ $order->reference }}</div>
                                </div>
                            @endif
                        </div>
                    </div>

                    <div class="pt-4 border-top border-light-subtle mb-5">
                        <div class="saas-label mb-4">System Metrics</div>
                        <div class="metric-timeline">
                            <div class="timeline-node">
                                <div class="metric-title">PROVIDER CREATED</div>
                                <div class="metric-time">
                                    {{ \Carbon\Carbon::parse($order->provider_created_at)->format('d M Y, h:i A') }}
                                </div>
                            </div>

                            <div class="timeline-node">
                                <div class="metric-title">RECORD INGESTED</div>
                                <div class="metric-time">
                                    {{ \Carbon\Carbon::parse($order->created_at)->format('d M Y, h:i A') }}
                                </div>
                            </div>

                            <div class="timeline-node timeline-node-active">
                                <div class="metric-title">LAST UPDATED</div>
                                <div class="metric-time">
                                    {{ \Carbon\Carbon::parse($order->updated_at)->format('d M Y, h:i A') }}
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="pt-4 border-top border-light-subtle">
                        <div class="saas-label mb-4">Status History</div>
                        @forelse($order->histories as $history)
                            <div class="border-bottom pb-2 mb-2 d-flex align-items-start gap-2">
                                <div class="flex-grow-1">
                                    <div class="fw-semibold text-dark d-flex align-items-center gap-2">
                                        <span class="category-micro-badge">{{ $history->old_status }}</span>
                                        <i class="bi bi-arrow-right text-muted" style="font-size: 11px;"></i>
                                        <span class="category-micro-badge">{{ $history->new_status }}</span>
                                    </div>
                                    <div class="metric-title mt-1">
                                        {{ \Carbon\Carbon::parse($history->created_at)->format('d M Y, h:i A') }}
                                    </div>
                                </div>
                            </div>
                        @empty
                            <div class="text-muted" style="font-size: 13px;">No history available</div>
                        @endforelse
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection
