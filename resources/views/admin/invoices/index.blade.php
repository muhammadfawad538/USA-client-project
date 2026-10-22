@extends('layouts.admin')
@section('title', 'Invoices | DGVault')
@section('content')
    <div class="main-card">
        @include('admin.partials.page-header', [
            'icon' => 'bi bi-receipt-cutoff',
            'title' => 'Invoices',
            'subtitle' => 'Supplier purchases, wallet top-ups and consumer sales, reported in NZD.',
        ])
    </div>

    <div class="container-fluid px-5 py-3">

        <div class="row g-3 mb-4">
            @php
                $cards = [
                    ['Money Out (NZD)', $expensesNzd, '#ef4444', 'bi-arrow-up-right'],
                    ['Money In (NZD)', $salesNzd, '#10b981', 'bi-arrow-down-left'],
                    ['Net (NZD)', $salesNzd - $expensesNzd, '#6366f1', 'bi-calculator'],
                ];
            @endphp
            @foreach ($cards as [$label, $value, $colour, $icon])
                <div class="col-12 col-md-4">
                    <div class="card premium-neo-card h-100 shadow-none">
                        <div class="card-body p-4 d-flex align-items-center gap-3">
                            <div class="d-flex align-items-center justify-content-center"
                                style="width:46px;height:46px;border-radius:12px;background:{{ $colour }}14;">
                                <i class="bi {{ $icon }}" style="color:{{ $colour }};font-size:1.2rem;"></i>
                            </div>
                            <div>
                                <div style="font-size:1.4rem;font-weight:800;color:#0f172a;line-height:1;">
                                    {{ number_format($value, 2) }}</div>
                                <div class="text-muted" style="font-size:0.78rem;font-weight:600;">{{ $label }}</div>
                            </div>
                        </div>
                    </div>
                </div>
            @endforeach
        </div>

        @if ($unconverted > 0)
            {{-- A gap is shown rather than filled with a guessed rate. --}}
            <div class="alert d-flex align-items-center justify-content-between gap-3 mb-4"
                style="background: rgba(245,158,11,0.07); border: 1px solid rgba(245,158,11,0.22); border-radius: 12px;">
                <div style="font-size: 0.84rem;">
                    <i class="bi bi-exclamation-triangle me-1" style="color:#f59e0b;"></i>
                    <strong>{{ $unconverted }}</strong> invoice(s) have no NZD figure — no published rate was
                    available for their currency. They are excluded from the totals above rather than converted at a
                    guessed rate.
                </div>
                <button class="btn btn-sm btn-outline-warning flex-shrink-0" id="backfillBtn">Convert at today's
                    rate</button>
            </div>
        @endif

        <form method="GET" class="card premium-neo-card shadow-none mb-4">
            <div class="card-body p-3 d-flex flex-wrap align-items-end gap-3">
                <div>
                    <label class="form-label mb-1" style="font-size:0.75rem;font-weight:600;">Type</label>
                    <select name="type" class="form-select form-select-sm">
                        <option value="all">All types</option>
                        @foreach ([
                            \App\Models\Invoice::TYPE_SUPPLIER_PURCHASE => 'Supplier purchase',
                            \App\Models\Invoice::TYPE_WALLET_TOPUP => 'Wallet top-up',
                            \App\Models\Invoice::TYPE_CONSUMER => 'Consumer sale',
                            \App\Models\Invoice::TYPE_MARKETPLACE_FEE => 'Marketplace fee',
                        ] as $value => $label)
                            <option value="{{ $value }}" @selected($filters['type'] === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="form-label mb-1" style="font-size:0.75rem;font-weight:600;">Source</label>
                    <select name="source" class="form-select form-select-sm">
                        <option value="all">All sources</option>
                        @foreach ($sources as $source)
                            <option value="{{ $source }}" @selected($filters['source'] === $source)>
                                {{ ucfirst($source) }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="form-label mb-1" style="font-size:0.75rem;font-weight:600;">From</label>
                    <input type="date" name="from" value="{{ $filters['from'] }}" class="form-control form-control-sm">
                </div>
                <div>
                    <label class="form-label mb-1" style="font-size:0.75rem;font-weight:600;">To</label>
                    <input type="date" name="to" value="{{ $filters['to'] }}" class="form-control form-control-sm">
                </div>
                <button class="btn btn-sm btn-primary">Filter</button>
                <a href="{{ route('admin.invoices.index') }}" class="btn btn-sm btn-light">Reset</a>
            </div>
        </form>

        <div class="card premium-neo-card shadow-none">
            <div class="card-body p-0">
                <div class="px-3 pt-3 mb-1">{{ $invoices->onEachSide(1)->links() }}</div>
                <div class="table-responsive">
                    <table class="table align-middle mb-0">
                        <thead>
                            <tr style="font-size:0.7rem;text-transform:uppercase;letter-spacing:0.4px;color:#64748b;">
                                <th class="ps-4 py-3">Date</th>
                                <th class="py-3">Type</th>
                                <th class="py-3">Source / Reference</th>
                                <th class="py-3 text-end">Original</th>
                                <th class="py-3 text-end">NZD</th>
                                <th class="py-3">Conversion</th>
                                <th class="py-3">Document</th>
                                <th class="py-3 pe-4"></th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($invoices as $invoice)
                                @php
                                    $typeUi = [
                                        \App\Models\Invoice::TYPE_SUPPLIER_PURCHASE => ['Supplier purchase', '#ef4444'],
                                        \App\Models\Invoice::TYPE_WALLET_TOPUP => ['Wallet top-up', '#f59e0b'],
                                        \App\Models\Invoice::TYPE_CONSUMER => ['Consumer sale', '#10b981'],
                                        \App\Models\Invoice::TYPE_MARKETPLACE_FEE => ['Marketplace fee', '#8b5cf6'],
                                    ][$invoice->type] ?? [$invoice->type, '#64748b'];
                                @endphp
                                <tr>
                                    <td class="ps-4 py-3" style="font-size:0.82rem;">
                                        {{ $invoice->issued_at?->format('j M Y') }}</td>
                                    <td class="py-3">
                                        <span class="badge"
                                            style="background:{{ $typeUi[1] }}18;color:{{ $typeUi[1] }};font-weight:600;">
                                            {{ $typeUi[0] }}</span>
                                    </td>
                                    <td class="py-3">
                                        <div class="text-dark" style="font-size:0.82rem;">{{ ucfirst($invoice->source) }}
                                        </div>
                                        <div class="text-muted" style="font-size:0.72rem;">
                                            {{ $invoice->external_id }}
                                            {{ $invoice->order_reference ? '· ' . $invoice->order_reference : '' }}
                                        </div>
                                    </td>
                                    <td class="py-3 text-end" style="font-size:0.82rem;">
                                        {{ number_format($invoice->amount, 2) }}
                                        <span class="text-muted">{{ strtoupper($invoice->currency) }}</span>
                                    </td>
                                    <td class="py-3 text-end fw-bold" style="font-size:0.85rem;">
                                        @if ($invoice->wasConverted())
                                            {{-- Three colours, not two. A wallet top-up is
                                                 neither a cost nor income: it is our own
                                                 money moved into a supplier's wallet, and
                                                 becomes a cost only when stock is bought. --}}
                                            <span
                                                style="color: {{ $invoice->isExpense() ? '#ef4444' : ($invoice->isPrepayment() ? '#64748b' : '#10b981') }};"
                                                @if ($invoice->isPrepayment()) title="A prepayment, not a deductible expense. It becomes a cost when stock is purchased with it." @endif>
                                                {{ number_format($invoice->amount_nzd, 2) }}
                                            </span>
                                        @else
                                            <span class="text-muted">—</span>
                                        @endif
                                    </td>
                                    <td class="py-3 text-muted" style="font-size:0.72rem;max-width:340px;">
                                        {{ $invoice->conversionNote() }}
                                    </td>
                                    <td class="py-3" style="font-size:0.78rem;">
                                        @if ($invoice->status === \App\Models\Invoice::STATUS_DOWNLOADED)
                                            <a href="{{ route('admin.invoices.download', $invoice) }}"
                                                class="btn btn-sm btn-outline-success py-0 px-2">
                                                <i class="bi bi-download"></i> Download
                                            </a>
                                        @elseif ($invoice->status === \App\Models\Invoice::STATUS_PENDING)
                                            <button type="button"
                                                class="btn btn-sm btn-outline-secondary py-0 px-2 retry-download-btn"
                                                data-url="{{ route('admin.invoices.retry.download', $invoice) }}">
                                                <i class="bi bi-arrow-clockwise"></i> Pending
                                            </button>
                                        @elseif ($invoice->status === \App\Models\Invoice::STATUS_FAILED)
                                            <button type="button"
                                                class="btn btn-sm btn-outline-danger py-0 px-2 retry-download-btn"
                                                data-url="{{ route('admin.invoices.retry.download', $invoice) }}">
                                                <i class="bi bi-arrow-clockwise"></i> Retry
                                            </button>
                                        @else
                                            <span class="text-muted">—</span>
                                        @endif
                                    </td>
                                    <td class="py-3 pe-4 text-end">
                                        <form method="POST" action="{{ route('admin.invoices.destroy', $invoice) }}"
                                            onsubmit="return confirm('Remove this invoice record? This cannot be undone.');">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-2"
                                                title="Delete this invoice record">
                                                <i class="bi bi-trash"></i>
                                            </button>
                                        </form>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="8" class="text-center py-5">
                                        <i class="bi bi-receipt d-block mb-2"
                                            style="font-size:2rem;color:#94a3b8;"></i>
                                        <div class="fw-bold text-dark">No invoices yet</div>
                                        <div class="text-muted" style="font-size:0.82rem;">
                                            Supplier purchases, wallet top-ups and sales appear here as they happen.
                                        </div>
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="mt-3">{{ $invoices->onEachSide(1)->links() }}</div>

        <div class="text-muted mt-3" style="font-size:0.76rem;">
            Amounts are converted using rates published by <strong>{{ $fxSource }}</strong>, captured at the time of
            each transaction. The rate and its date are stored on every invoice, so a figure can always be traced back
            to its source.
        </div>

        {{-- G2A's own official API documentation states plainly that billing/invoices are
             not API-accessible at all ("get in touch with our Seller Support team") --
             confirmed by reading it directly, not assumed. G2G's commission arrives as a
             monthly email (G2GService has no invoice endpoint). A wallet top-up is likewise
             something an operator does, not something every supplier reports back. This is
             the honest way each gets into the books: recorded by hand, with the document
             attached when there is one, rather than this screen pretending to auto-fetch
             from an endpoint nobody has confirmed exists. --}}
        <div class="card premium-neo-card shadow-none mt-4">
            <div class="card-body p-4">
                <h6 class="fw-bold text-dark mb-1" style="font-size: 0.9rem;">
                    <i class="bi bi-pencil-square me-1"></i> Record an invoice manually
                </h6>
                <p class="text-muted mb-3" style="font-size: 0.76rem;">
                    For anything with no API to pull from -- a G2G commission invoice (emailed
                    monthly, not fetchable), a G2A fee (per G2A's own API documentation, billing is
                    not API-accessible at all -- contact Seller Support), or a wallet top-up.
                    Attach the document you were sent, if any, and it downloads from this screen
                    exactly like a fetched one would.
                </p>
                <form method="POST" action="{{ route('admin.invoices.manual') }}" enctype="multipart/form-data"
                    class="row g-2 align-items-end">
                    @csrf
                    <div class="col-6 col-md-2">
                        <label class="form-label mb-1" style="font-size: 0.72rem;">Type</label>
                        <select name="type" required class="form-select form-select-sm">
                            <option value="{{ \App\Models\Invoice::TYPE_MARKETPLACE_FEE }}">Marketplace fee</option>
                            <option value="{{ \App\Models\Invoice::TYPE_WALLET_TOPUP }}">Wallet top-up</option>
                            <option value="{{ \App\Models\Invoice::TYPE_CONSUMER }}">Consumer sale</option>
                            <option value="{{ \App\Models\Invoice::TYPE_SUPPLIER_PURCHASE }}">Supplier purchase</option>
                        </select>
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label mb-1" style="font-size: 0.72rem;">Source</label>
                        <input type="text" name="source" required placeholder="g2g / g2a / relograde ..."
                            class="form-control form-control-sm">
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label mb-1" style="font-size: 0.72rem;">Reference</label>
                        <input type="text" name="external_id" required placeholder="Their invoice/reference number"
                            class="form-control form-control-sm">
                    </div>
                    <div class="col-6 col-md-1">
                        <label class="form-label mb-1" style="font-size: 0.72rem;">Amount</label>
                        <input type="number" step="0.01" name="amount" required class="form-control form-control-sm">
                    </div>
                    <div class="col-6 col-md-1">
                        <label class="form-label mb-1" style="font-size: 0.72rem;">Currency</label>
                        <input type="text" name="currency" maxlength="10" placeholder="NZD"
                            class="form-control form-control-sm">
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label mb-1" style="font-size: 0.72rem;">Issued</label>
                        <input type="date" name="issued_at" required class="form-control form-control-sm">
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label mb-1" style="font-size: 0.72rem;">Document (optional)</label>
                        <input type="file" name="document" accept=".pdf,.jpg,.jpeg,.png"
                            class="form-control form-control-sm">
                    </div>
                    <div class="col-6 col-md-2">
                        <button type="submit" class="btn btn-sm btn-primary w-100">Record</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
@endsection

@push('scripts')
    <script>
        (function () {
            const btn = document.getElementById('backfillBtn');
            if (!btn) return;

            btn.addEventListener('click', () => {
                btn.disabled = true;
                btn.textContent = 'Converting…';

                fetch(@json(route('admin.invoices.backfill')), {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': @json(csrf_token()),
                        'Accept': 'application/json',
                    },
                })
                    .then(r => r.json())
                    .then(res => { if (res.status) location.reload(); else btn.disabled = false; })
                    .catch(() => { btn.disabled = false; btn.textContent = "Convert at today's rate"; });
            });
        })();

        (function () {
            document.querySelectorAll('.retry-download-btn').forEach(btn => {
                btn.addEventListener('click', () => {
                    btn.disabled = true;

                    fetch(btn.dataset.url, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': @json(csrf_token()),
                            'Accept': 'application/json',
                        },
                    })
                        .then(r => r.json())
                        .then(() => location.reload())
                        .catch(() => { btn.disabled = false; });
                });
            });
        })();
    </script>
@endpush
