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
                            <span class="text-muted">Commission
                                <strong class="text-dark">{{ number_format($pricingSettings['commission'], 2) }}%</strong>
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

                    @if ($pricingSettings['commission'] <= 0)
                        <div class="mx-4 mb-3 px-3 py-2"
                            style="background: rgba(245,158,11,0.07); border: 1px solid rgba(245,158,11,0.2); border-radius: 10px; font-size: 0.78rem;">
                            <i class="bi bi-exclamation-triangle me-1" style="color:#f59e0b;"></i>
                            Marketplace commission is set to 0%, so "net profit" below is the same as gross. Set your
                            real G2G commission rate for these figures to reflect what actually reaches you.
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
                        </div>
                    </div>
                </div>
            @endforeach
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
