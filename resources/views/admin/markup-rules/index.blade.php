@extends('layouts.admin')
@section('title', 'Margin Architecture | DGVault')
@section('content')
    <div class="main-card">
        @include('admin.partials.page-header', [
            'icon' => 'bi bi-shield-lock',
            'title' => 'Live Margin Architecture',
            'subtitle' => 'Real-time arbitrage optimization synchronized with vendor discounts.',
        ])

        @include('admin.partials.advanced-filter', [
            'filters' => [],
        ])
    </div>
    <div class="container-fluid px-5 py-3">

        {{-- store()/rescope()'s own validation (including the new range-overlap
             check) redirects back with session errors; nothing on this page
             rendered them before, so a rejected submission looked like
             nothing happened at all. --}}
        @if ($errors->any())
            <div class="alert d-flex align-items-start gap-3 mb-4"
                style="background: rgba(239,68,68,0.06); border: 1px solid rgba(239,68,68,0.2); border-radius: 12px;">
                <i class="bi bi-exclamation-octagon-fill" style="color:#ef4444;font-size:1.1rem;"></i>
                <div style="font-size: 0.85rem; line-height: 1.55;">
                    @foreach ($errors->all() as $error)
                        <div>{{ $error }}</div>
                    @endforeach
                </div>
            </div>
        @endif

        @if (session('success'))
            <div class="alert mb-4"
                style="background: rgba(16,185,129,0.06); border: 1px solid rgba(16,185,129,0.2); border-radius: 12px; font-size: 0.85rem;">
                <i class="bi bi-check-circle me-1" style="color:#10b981;"></i> {{ session('success') }}
            </div>
        @endif

        {{-- What the current rules actually produce, on real catalog products.
             Editing a markup without seeing its effect is how a storefront ends up
             listing at a loss. --}}
        @if (!empty($preview))
            <div class="card premium-neo-card shadow-none mb-4">
                <div class="card-body p-0">
                    <div class="d-flex align-items-center justify-content-between px-4 pt-4 pb-3 flex-wrap gap-2">
                        <div>
                            <h6 class="fw-bold text-dark mb-1" style="font-size: 0.95rem;">
                                <i class="bi bi-calculator me-1"></i> Live Price Preview
                            </h6>
                            <div class="text-muted" style="font-size: 0.8rem;">
                                Real products from your catalog, priced by the rules below. Save a change and reload to
                                see it here.
                            </div>
                        </div>
                        <div class="d-flex gap-3 flex-wrap" style="font-size: 0.75rem;">
                            <span class="text-muted">G2G Commission
                                <strong class="text-dark">{{ number_format($pricingSettings['commission'], 2) }}%</strong>
                            </span>
                            <span class="text-muted">G2A Commission
                                <strong class="text-dark">{{ number_format($pricingSettings['commission_g2a'], 2) }}%</strong>
                            </span>
                            <span class="text-muted">Storefront Fee <span class="text-muted" style="font-size:0.68rem;">(optional)</span>
                                <strong class="text-dark">{{ number_format($pricingSettings['commission_storefront'], 2) }}%</strong>
                            </span>
                            <span class="text-muted">Profit floor
                                <strong
                                    class="text-dark">{{ number_format($pricingSettings['floor_amount'], 2) }}</strong>
                            </span>
                            <span class="text-muted">Negative tier
                                <strong class="text-dark">{{ $pricingSettings['negative_policy'] }}</strong>
                            </span>
                            <span class="text-muted">Minimum listing price
                                <strong
                                    class="text-dark">{{ number_format($pricingSettings['minimum_retail_price'], 2) }}</strong>
                            </span>
                        </div>
                    </div>

                    @if ($pricingSettings['commission'] <= 0 || $pricingSettings['commission_g2a'] <= 0)
                        <div class="mx-4 mb-3 px-3 py-2"
                            style="background: rgba(245,158,11,0.07); border: 1px solid rgba(245,158,11,0.2); border-radius: 10px; font-size: 0.78rem;">
                            <i class="bi bi-exclamation-triangle me-1" style="color:#f59e0b;"></i>
                            @if ($pricingSettings['commission'] <= 0 && $pricingSettings['commission_g2a'] <= 0)
                                Both marketplace commissions are set to 0%, so "net profit" below is the same as gross.
                                Set your real G2G and G2A commission rates for these figures to reflect what actually
                                reaches you.
                            @elseif ($pricingSettings['commission'] <= 0)
                                G2G commission is set to 0%, so "net profit" for G2G products below is the same as
                                gross. Set your real G2G commission rate for these figures to reflect what actually
                                reaches you.
                            @else
                                G2A commission is set to 0%, so "net profit" for G2A products below is the same as
                                gross. Set your real G2A commission rate for these figures to reflect what actually
                                reaches you.
                            @endif
                        </div>
                    @endif

                    <div class="table-responsive">
                        <table class="table align-middle mb-0">
                            <thead>
                                <tr
                                    style="font-size:0.7rem;text-transform:uppercase;letter-spacing:0.4px;color:#64748b;">
                                    <th class="ps-4 py-2">Product</th>
                                    <th class="py-2 text-end">Cost</th>
                                    <th class="py-2 text-end">Discount</th>
                                    <th class="py-2">Tier</th>
                                    <th class="py-2 text-end">Markup</th>
                                    <th class="py-2 text-end">Lists At</th>
                                    <th class="py-2 text-end">Net Profit</th>
                                    <th class="py-2 pe-4">Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($preview as $row)
                                    @php $p = $row['pricing']; @endphp
                                    <tr>
                                        <td class="ps-4 py-2">
                                            <div class="text-dark" style="font-size:0.82rem;">{{ $row['name'] }}</div>
                                            @if (!empty($p->notes))
                                                <div class="text-muted" style="font-size:0.72rem;">
                                                    {{ $p->notes[0] }}</div>
                                            @endif
                                        </td>
                                        <td class="py-2 text-end" style="font-size:0.82rem;">
                                            {{ number_format($p->cost, 2) }}</td>
                                        <td class="py-2 text-end" style="font-size:0.82rem;">
                                            <span
                                                style="color: {{ $p->discountPercent < 0 ? '#ef4444' : '#0f172a' }};">
                                                {{ number_format($p->discountPercent, 1) }}%
                                            </span>
                                        </td>
                                        <td class="py-2">
                                            <span class="badge"
                                                style="background:rgba(99,102,241,0.1);color:#6366f1;font-weight:600;">
                                                {{ $p->tierLabel() }}
                                            </span>
                                        </td>
                                        <td class="py-2 text-end" style="font-size:0.82rem;">
                                            {{ number_format($p->markupPercent, 1) }}%</td>
                                        <td class="py-2 text-end fw-bold" style="font-size:0.85rem;">
                                            {{ number_format($p->listPrice, 2) }}
                                            @if ($p->floorApplied)
                                                <i class="bi bi-arrow-up-short" style="color:#10b981;"
                                                    title="Raised to meet the profit floor"></i>
                                            @endif
                                        </td>
                                        <td class="py-2 text-end fw-bold" style="font-size:0.85rem;">
                                            <span style="color: {{ $p->isProfitable() ? '#10b981' : '#ef4444' }};">
                                                {{ number_format($p->netProfit, 2) }}
                                            </span>
                                        </td>
                                        <td class="py-2 pe-4">
                                            @if ($p->shouldList)
                                                <span class="badge"
                                                    style="background:rgba(16,185,129,0.1);color:#10b981;font-weight:600;">Would
                                                    list</span>
                                            @else
                                                <span class="badge"
                                                    style="background:rgba(245,158,11,0.12);color:#b45309;font-weight:600;">Held
                                                    for review</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        @endif

        <div class="row g-4">
            @foreach ($rules as $index => $rule)
                @php
                    // Styled by the rule's own label rather than its position. The
                    // list used to be three fixed tiers, so position was a safe
                    // proxy for identity; adding the negative tier — which sorts
                    // first — shifted every card and mislabelled all of them.
                    $palette = [
                        'Negative' => ['badge' => '#ef4444', 'bg' => 'rgba(239, 68, 68, 0.06)'],
                        'Baseline' => ['badge' => '#3b82f6', 'bg' => 'rgba(59, 130, 246, 0.06)'],
                        'Accelerated' => ['badge' => '#10b981', 'bg' => 'rgba(16, 185, 129, 0.06)'],
                        'Max Leverage' => ['badge' => '#8b5cf6', 'bg' => 'rgba(139, 92, 246, 0.06)'],
                    ];

                    $isNegativeTier = $rule->min_discount < 0;
                    $label = $rule->label ?: 'Tier ' . chr(65 + $index);
                    $ui = $palette[$label] ?? ['badge' => '#64748b', 'bg' => 'rgba(100, 116, 139, 0.06)'];

                    $scope = collect([$rule->supplier_key, $rule->marketplace])->filter()->implode(' · ');
                @endphp

                <div class="col-12 col-md-4">
                    <div class="card premium-neo-card card-rule-{{ $index }} h-100 shadow-none rule-container-block"
                        data-id="{{ $rule->id }}">
                        <div class="card-body p-4.5 d-flex flex-column justify-content-between">
                            <div>
                                <div class="d-flex align-items-center justify-content-between mb-4">
                                    <span
                                        style="font-size: 0.68rem; font-weight: 800; background: {{ $ui['bg'] }}; color: {{ $ui['badge'] }}; padding: 4px 10px; border-radius: 8px; letter-spacing: 0.5px; text-transform: uppercase;">
                                        {{ $label }}{{ $scope ? ' — ' . $scope : '' }}
                                    </span>
                                    <input class="ios-switch rule-active-toggle" type="checkbox"
                                        data-id="{{ $rule->id }}" {{ $rule->is_active ? 'checked' : '' }}
                                        role="switch">
                                </div>

                                <div class="neo-range-sub mb-1">
                                    {{ $isNegativeTier ? 'Cost Above Face Value' : 'Supplier Discount Range' }}</div>
                                <div class="neo-range-title mb-3 d-flex align-items-baseline gap-1">
                                    @if ($isNegativeTier)
                                        <span>Any</span>
                                        <span
                                            style="font-size: 1.1rem; color: #64748b; font-weight: 600; margin-left: 4px;">Overpay</span>
                                    @else
                                        <span>{{ number_format($rule->min_discount, 0) }}</span>
                                        <span style="font-size: 1rem; color: #94a3b8; font-weight: 500;">to</span>
                                        <span>{{ number_format($rule->max_discount, 0) }}%</span>
                                        <span
                                            style="font-size: 1.1rem; color: #64748b; font-weight: 600; margin-left: 4px;">Off</span>
                                    @endif
                                </div>

                                <h6 class="fw-bold text-dark mb-2" style="font-size: 0.95rem;">
                                    {{ $label }} Tier</h6>
                                <p class="text-muted style-desc mb-4"
                                    style="font-size: 0.82rem; line-height: 1.5; min-height: 45px;">
                                    @if ($isNegativeTier)
                                        Applies when the supplier charges <strong>more</strong> than the product's face
                                        value. These are held for review rather than listed automatically — change that
                                        in Settings.
                                    @elseif ($rule->min_discount == 0)
                                        Applies to products bought at or near face value. Preserves the default retail
                                        margin.
                                    @elseif ($rule->min_discount < 21)
                                        Applies as supplier discounts widen, scaling the margin up with them.
                                    @else
                                        Applies to deeply discounted stock, where the widest margin can be taken.
                                    @endif
                                </p>
                            </div>

                            <div class="pt-4 border-top" style="border-color: #f1f5f9 !important;">
                                <div class="d-flex align-items-center justify-content-between mb-2">
                                    <span class="text-dark font-semibold" style="font-size: 0.8rem;">Automated Profit
                                        Yield</span>
                                    <span
                                        class="small font-bold d-flex align-items-center gap-1 status-text-label {{ $rule->is_active ? 'text-success' : 'text-secondary' }}">
                                        <span
                                            class="{{ $rule->is_active ? 'status-badge-live' : 'status-badge-stale' }}"></span>
                                        <span>{{ $rule->is_active ? 'Active' : 'Disabled' }}</span>
                                    </span>
                                </div>

                                <div class="glass-input-wrapper">
                                    <span style="color: #64748b; font-size: 0.9rem; font-weight: 500;"><i
                                            class="ti ti-shield-bolt me-1"></i> Markup</span>
                                    <div class="d-flex align-items-center gap-1">
                                        <input type="number" step="0.01" data-id="{{ $rule->id }}"
                                            value="{{ $rule->markup_percentage }}" class="rule-markup-input" min="0"
                                            max="100">
                                        <span class="fw-extrabold text-dark"
                                            style="font-size: 1.1rem; margin-left: 2px;">%</span>
                                    </div>
                                </div>
                            </div>

                            {{-- Scope: the fields update()/autoSave() deliberately never touch.
                                 A plain form submit, not AJAX -- this is a rare, deliberate edit,
                                 not the frequent percentage tweak above. --}}
                            <details class="mt-3 pt-3 border-top" style="border-color: #f1f5f9 !important;">
                                <summary class="text-muted" style="font-size: 0.75rem; cursor: pointer;">
                                    Edit scope &amp; range
                                </summary>
                                <form method="POST"
                                    action="{{ route('admin.markup.rules.rescope', $rule) }}"
                                    class="mt-2 d-flex flex-column gap-2">
                                    @csrf
                                    <input type="text" name="label" value="{{ $rule->label }}"
                                        placeholder="Label" class="form-control form-control-sm">
                                    <div class="d-flex gap-2">
                                        <input type="number" step="0.01" name="min_discount"
                                            value="{{ $rule->min_discount }}" placeholder="Min discount %"
                                            class="form-control form-control-sm">
                                        <input type="number" step="0.01" name="max_discount"
                                            value="{{ $rule->max_discount }}" placeholder="Max discount %"
                                            class="form-control form-control-sm">
                                    </div>
                                    <input type="number" step="0.01" name="markup_percentage"
                                        value="{{ $rule->markup_percentage }}" placeholder="Markup %"
                                        class="form-control form-control-sm">
                                    <div class="d-flex gap-2">
                                        <input type="text" name="supplier_key" value="{{ $rule->supplier_key }}"
                                            placeholder="Supplier (blank = all)"
                                            class="form-control form-control-sm">
                                        <input type="text" name="marketplace" value="{{ $rule->marketplace }}"
                                            placeholder="Marketplace (blank = all)"
                                            class="form-control form-control-sm">
                                    </div>
                                    <div class="d-flex gap-2">
                                        <button type="submit" class="btn btn-sm btn-outline-primary flex-fill">Save
                                            scope</button>
                                    </div>
                                </form>
                                <form method="POST" action="{{ route('admin.markup.rules.destroy', $rule) }}"
                                    class="mt-2"
                                    onsubmit="return confirm('Remove this rule? Products in its range will fall back to whatever rule, if any, now matches instead.');">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="btn btn-sm btn-outline-danger w-100">Delete
                                        rule</button>
                                </form>
                            </details>
                        </div>
                    </div>
                </div>
            @endforeach
        </div>

        {{-- Create a new rule -- the piece this screen was missing entirely: previously
             a new per-supplier or per-marketplace rule could only be added by hand,
             directly in the database. --}}
        <div class="card premium-neo-card shadow-none mt-4">
            <div class="card-body p-4">
                <h6 class="fw-bold text-dark mb-3" style="font-size: 0.9rem;">
                    <i class="bi bi-plus-circle me-1"></i> Add a markup rule
                </h6>
                <form method="POST" action="{{ route('admin.markup.rules.store') }}"
                    class="row g-2 align-items-end">
                    @csrf
                    <div class="col-6 col-md-2">
                        <label class="form-label mb-1" style="font-size: 0.72rem;">Label</label>
                        <input type="text" name="label" class="form-control form-control-sm">
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label mb-1" style="font-size: 0.72rem;">Min discount %</label>
                        <input type="number" step="0.01" name="min_discount" required
                            class="form-control form-control-sm">
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label mb-1" style="font-size: 0.72rem;">Max discount %</label>
                        <input type="number" step="0.01" name="max_discount" required
                            class="form-control form-control-sm">
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label mb-1" style="font-size: 0.72rem;">Markup %</label>
                        <input type="number" step="0.01" name="markup_percentage" required
                            class="form-control form-control-sm">
                    </div>
                    <div class="col-6 col-md-2">
                        <label class="form-label mb-1" style="font-size: 0.72rem;">Supplier (blank = all)</label>
                        <input type="text" name="supplier_key" class="form-control form-control-sm">
                    </div>
                    <div class="col-6 col-md-1">
                        <label class="form-label mb-1" style="font-size: 0.72rem;">Marketplace</label>
                        <input type="text" name="marketplace" placeholder="g2g/g2a/storefront"
                            class="form-control form-control-sm">
                    </div>
                    <div class="col-6 col-md-1">
                        <div class="form-check mb-1">
                            <input type="checkbox" name="is_active" value="1" checked
                                class="form-check-input" id="newRuleActive">
                            <label class="form-check-label" for="newRuleActive" style="font-size: 0.72rem;">Active</label>
                        </div>
                        <button type="submit" class="btn btn-sm btn-primary w-100">Add</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
@endsection

@push('scripts')
    <script>
        $(document).ready(function() {

            $(document).on('focus', '.rule-markup-input', function() {
                let input = $(this);
                let currentVal = parseFloat(input.val());

                if (!isNaN(currentVal)) {
                    input.val(currentVal);
                    input.data('old-val', currentVal.toFixed(2));
                }
            });

            $(document).on('blur', '.rule-markup-input', function() {
                let input = $(this);
                let id = input.data('id');
                let oldVal = parseFloat(input.data('old-val'));
                let value = parseFloat(input.val());

                if (isNaN(value) || value < 0) {
                    value = 0.00;
                } else if (value > 100) {
                    value = 100.00;
                }

                let formattedValue = value.toFixed(2);
                input.val(formattedValue);

                if (!isNaN(oldVal) && oldVal.toFixed(2) === formattedValue) {
                    return;
                }

                executeAutoSave({
                    id: id,
                    markup_percentage: formattedValue
                });
            });

            $(document).on('change', '.rule-active-toggle', function() {
                let checkbox = $(this);
                let id = checkbox.data('id');
                let isActive = checkbox.is(':checked') ? 1 : 0;
                let cardBlock = checkbox.closest('.rule-container-block');
                let statusLabel = cardBlock.find('.status-text-label');

                if (isActive === 1) {
                    statusLabel.removeClass('text-secondary').addClass('text-success')
                        .html('<span class="status-badge-live"></span> <span>Active</span>');
                } else {
                    statusLabel.removeClass('text-success').addClass('text-secondary')
                        .html('<span class="status-badge-stale"></span> <span>Disabled</span>');
                }

                executeAutoSave({
                    id: id,
                    is_active: isActive
                }, checkbox);
            });

            function executeAutoSave(payloadData, fallbackCheckbox = null) {
                showLoader('Syncing pricing parameters with live core architecture...');

                $.ajax({
                    url: "{{ route('admin.markup.rules.auto.save') }}",
                    type: 'POST',
                    data: Object.assign({
                        _token: '{{ csrf_token() }}'
                    }, payloadData),
                    success: function(res) {
                        Swal.close();
                        if (res.status) {
                            showSuccess(
                                'Deployment Complete',
                                'New pricing matrix parameters have been successfully deployed onto production servers.'
                            );
                        }
                    },
                    error: function(xhr) {
                        Swal.close();

                        if (fallbackCheckbox) {
                            fallbackCheckbox.prop('checked', !fallbackCheckbox.prop('checked'));
                            let cardBlock = fallbackCheckbox.closest('.rule-container-block');
                            let statusLabel = cardBlock.find('.status-text-label');
                            if (fallbackCheckbox.is(':checked')) {
                                statusLabel.removeClass('text-secondary').addClass('text-success')
                                    .html(
                                        '<span class="status-badge-live"></span> <span>Active</span>');
                            } else {
                                statusLabel.removeClass('text-success').addClass('text-secondary')
                                    .html(
                                        '<span class="status-badge-stale"></span> <span>Disabled</span>'
                                    );
                            }
                        }

                        showError(
                            'Synchronization Dropped',
                            xhr.responseJSON?.message ||
                            'Failed to update gateway rules due to an unexpected core connection failure.'
                        );
                    }
                });
            }
        });
    </script>
@endpush
