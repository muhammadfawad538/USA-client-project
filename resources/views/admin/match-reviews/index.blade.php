@extends('layouts.admin')
@section('title', 'Match Reviews | DGVault')
@section('content')
    <div class="main-card">
        @include('admin.partials.page-header', [
            'icon' => 'bi bi-diagram-3',
            'title' => 'Product Match Reviews',
            'subtitle' =>
                'Products the matcher would not map automatically. Nothing here is listed on G2G until it is mapped.',
        ])
    </div>

    <div class="container-fluid px-5 py-3">

        {{-- Why this screen exists. The matcher refusing to guess is the safety
             behaviour, so the empty state is a success state, not an error. --}}
        <div class="alert d-flex align-items-start gap-3 mb-4"
            style="background: rgba(59,130,246,0.06); border: 1px solid rgba(59,130,246,0.18); border-radius: 12px;">
            <i class="bi bi-info-circle-fill" style="color:#3b82f6; font-size:1.1rem;"></i>
            <div style="font-size: 0.85rem; line-height: 1.55;">
                The matcher only maps a product when it is confident. Anything ambiguous, region-conflicting or
                unrecognised is held here instead of being published, because listing the wrong item costs a refund
                and a rating hit. Map a product below and it will publish on the next sync.
            </div>
        </div>

        <div class="row g-3 mb-4">
            @php
                $cards = [
                    ['label' => 'Awaiting Review', 'value' => $pendingCount,  'color' => '#f59e0b', 'icon' => 'bi-hourglass-split', 'key' => 'pending'],
                    ['label' => 'Resolved',        'value' => $resolvedCount, 'color' => '#10b981', 'icon' => 'bi-check2-circle',   'key' => 'resolved'],
                    ['label' => 'Manual Mappings', 'value' => $overrideCount, 'color' => '#8b5cf6', 'icon' => 'bi-pin-angle',       'key' => 'all'],
                ];
            @endphp
            @foreach ($cards as $card)
                <div class="col-12 col-md-4">
                    {{-- Preserves every active filter, not just status, so picking a
                         card does not silently drop a search/brand/region/marketplace
                         the operator already had set. --}}
                    <a href="{{ route('admin.match.reviews.index', array_merge(request()->query(), ['status' => $card['key']])) }}"
                        class="text-decoration-none">
                        <div class="card premium-neo-card h-100 shadow-none {{ $status === $card['key'] ? 'border-primary' : '' }}">
                            <div class="card-body p-4 d-flex align-items-center gap-3">
                                <div class="d-flex align-items-center justify-content-center"
                                    style="width:46px;height:46px;border-radius:12px;background:{{ $card['color'] }}14;">
                                    <i class="bi {{ $card['icon'] }}" style="color:{{ $card['color'] }};font-size:1.2rem;"></i>
                                </div>
                                <div>
                                    <div style="font-size:1.5rem;font-weight:800;color:#0f172a;line-height:1;">
                                        {{ number_format($card['value']) }}</div>
                                    <div class="text-muted" style="font-size:0.78rem;font-weight:600;">
                                        {{ $card['label'] }}</div>
                                </div>
                            </div>
                        </div>
                    </a>
                </div>
            @endforeach
        </div>

        <form method="GET" class="d-flex flex-wrap gap-2 mb-4">
            <input type="hidden" name="status" value="{{ $status }}">
            <input type="text" name="q" value="{{ $search }}" class="form-control form-control-sm"
                placeholder="Search by product name or brand" style="max-width:280px;">

            <select name="marketplace" class="form-select form-select-sm" style="max-width:190px;">
                @foreach ($marketplaces as $key => $label)
                    <option value="{{ $key }}" @selected($marketplace === $key)>{{ $label }}</option>
                @endforeach
            </select>

            <select name="brand" class="form-select form-select-sm" style="max-width:170px;">
                <option value="">All brands</option>
                @foreach ($brands as $key)
                    <option value="{{ $key }}" @selected($brand === $key)>{{ $key }}</option>
                @endforeach
            </select>

            <select name="region" class="form-select form-select-sm" style="max-width:130px;">
                <option value="">All regions</option>
                @foreach ($regions as $key)
                    <option value="{{ $key }}" @selected($region === $key)>{{ $key }}</option>
                @endforeach
            </select>

            <select name="supplier" class="form-select form-select-sm" style="max-width:170px;">
                <option value="">All suppliers</option>
                @foreach ($suppliers as $key => $label)
                    <option value="{{ $key }}" @selected($supplier === $key)>{{ $label }}</option>
                @endforeach
            </select>

            <button class="btn btn-sm btn-primary">Search</button>
            @if ($search || $brand || $region || $supplier || $marketplace !== \App\Models\MarketplaceOrder::MARKETPLACE_G2G)
                <a href="{{ route('admin.match.reviews.index', ['status' => $status]) }}" class="btn btn-sm btn-light">Reset</a>
            @endif
        </form>

        <div class="card premium-neo-card shadow-none">
            <div class="card-body p-0">
                <div class="px-3 pt-3 mb-1">{{ $reviews->onEachSide(1)->links() }}</div>
                <div class="table-responsive">
                    <table class="table align-middle mb-0">
                        <thead>
                            <tr style="font-size:0.72rem;text-transform:uppercase;letter-spacing:0.4px;color:#64748b;">
                                <th class="ps-4 py-3">Local Product</th>
                                <th class="py-3">Parsed As</th>
                                <th class="py-3">Why It Was Held</th>
                                <th class="py-3 text-center">Best Score</th>
                                <th class="py-3 text-end pe-4">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($reviews as $review)
                                <tr data-product-id="{{ $review->product_id }}">
                                    <td class="ps-4 py-3">
                                        <div class="fw-bold text-dark" style="font-size:0.86rem;">
                                            {{ $review->product_name }}</div>
                                        <div class="text-muted" style="font-size:0.74rem;">
                                            {{ $review->candidate_count }} candidate(s) checked
                                        </div>
                                    </td>
                                    <td class="py-3">
                                        <span class="badge"
                                            style="background:rgba(99,102,241,0.1);color:#6366f1;font-weight:600;">
                                            {{ $review->parsed_brand ?: 'unparsed' }}
                                        </span>
                                        @if ($review->parsed_region)
                                            <span class="badge"
                                                style="background:rgba(16,185,129,0.1);color:#10b981;font-weight:600;">
                                                {{ $review->parsed_region }}
                                            </span>
                                        @endif
                                    </td>
                                    <td class="py-3">
                                        <div class="text-muted" style="font-size:0.78rem;max-width:420px;">
                                            {{ $review->reason }}</div>
                                        @if ($review->best_candidate_name)
                                            <div style="font-size:0.72rem;color:#94a3b8;">
                                                Closest: {{ $review->best_candidate_name }}
                                            </div>
                                        @endif
                                    </td>
                                    <td class="py-3 text-center">
                                        @php
                                            $score = (float) $review->best_score;
                                            $scoreColor = $score >= 0.5 ? '#f59e0b' : '#94a3b8';
                                        @endphp
                                        <span class="fw-bold"
                                            style="font-size:0.85rem;color:{{ $scoreColor }};">
                                            {{ number_format($score, 2) }}
                                        </span>
                                    </td>
                                    <td class="py-3 text-end pe-4">
                                        @if ($review->status === \App\Models\MarketplaceMatchReview::STATUS_RESOLVED)
                                            <button class="btn btn-sm btn-outline-secondary btn-unmap"
                                                data-product-id="{{ $review->product_id }}">
                                                <i class="bi bi-x-lg"></i> Unmap
                                            </button>
                                        @else
                                            <button class="btn btn-sm btn-primary btn-map"
                                                data-product-id="{{ $review->product_id }}"
                                                data-product-name="{{ $review->product_name }}"
                                                data-marketplace="{{ $review->marketplace }}">
                                                <i class="bi bi-link-45deg"></i> Map Manually
                                            </button>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="5" class="text-center py-5">
                                        <i class="bi bi-check2-circle d-block mb-2"
                                            style="font-size:2rem;color:#10b981;"></i>
                                        <div class="fw-bold text-dark">Nothing waiting for review</div>
                                        <div class="text-muted" style="font-size:0.82rem;">
                                            Every synced product was matched confidently.
                                        </div>
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="mt-3">{{ $reviews->onEachSide(1)->links() }}</div>
    </div>

    {{-- Manual mapping picker --}}
    <div class="modal fade" id="mapModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered modal-lg">
            <div class="modal-content" style="border-radius:16px;border:none;">
                <div class="modal-header border-0 pb-0">
                    <div>
                        <h5 class="modal-title fw-bold">Map Product Manually</h5>
                        <div class="text-muted" style="font-size:0.8rem;" id="mapModalProduct"></div>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" id="mapProductId">

                    <label class="form-label fw-semibold" style="font-size:0.82rem;" id="candidateSearchLabel">Search G2G products</label>
                    <div class="form-text mb-1" style="font-size:0.72rem;" id="candidateSearchHint">
                        Searches G2G's own cached catalogue. If nothing comes up, it may not be synced locally yet.
                    </div>
                    <input type="text" class="form-control mb-3" id="candidateSearch"
                        placeholder="Type a brand name, e.g. Amazon">

                    <div id="candidateList" class="border rounded"
                        style="max-height:280px;overflow-y:auto;border-color:#e2e8f0 !important;"></div>

                    {{--
                        OBSOLETE -- "Manual G2G Product" paste-an-id-or-URL field.

                        Was the only way to reach a brand past G2G's thousand-brand-
                        per-service listing cap (Aircash, Paysafecard, Netflix), which
                        never appeared in the search picker above no matter what was
                        typed. G2G brands are now fully synced, so the search picker
                        above always finds a candidate and this fallback is no longer
                        needed. Commented out rather than deleted, in case brand
                        coverage ever regresses and this is needed again -- see the
                        matching commented-out block in MatchReviewController::store()
                        and the (also commented out) extractG2GProductId()/
                        looksLikeG2GProductId()/GENERIC_URL_SEGMENTS below it.

                    <label class="form-label fw-semibold mt-3" style="font-size:0.82rem;">
                        Manual G2G Product
                    </label>
                    <input type="text" class="form-control" id="mapManualId"
                        placeholder="Paste a G2G product URL, or the exact product ID">
                    <div class="form-text" style="font-size:0.75rem;">
                        Use this when the product isn't in the search above. Paste the G2G product URL, or the exact ID.
                    </div>
                    --}}
                    <div id="manualIdError" class="text-danger mt-1" style="font-size:0.78rem;" hidden></div>

                    {{-- The four the client asked to be able to pin explicitly. --}}
                    <div class="mt-3 p-3 rounded" style="background:#f8fafc;border:1px solid #e2e8f0;">
                        <div class="fw-semibold mb-1" style="font-size:0.82rem;">Lock attributes (optional)</div>
                        <div class="form-text mb-3" style="font-size:0.75rem;">
                            Anything set here overrides what the match resolves, and stays fixed on every future sync.
                            Leave blank to let the marketplace listing supply it.
                        </div>
                        <div class="row g-2">
                            <div class="col-md-6">
                                <label class="form-label" style="font-size:0.78rem;">Category</label>
                                <input type="text" class="form-control form-control-sm" id="lockCategory" placeholder="e.g. Gift Cards">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" style="font-size:0.78rem;">Region</label>
                                <input type="text" class="form-control form-control-sm" id="lockRegion" placeholder="e.g. EU">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" style="font-size:0.78rem;">Platform</label>
                                <input type="text" class="form-control form-control-sm" id="lockPlatform" placeholder="e.g. Netflix">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label" style="font-size:0.78rem;">Value</label>
                                <input type="number" step="0.01" min="0" class="form-control form-control-sm" id="lockValue" placeholder="25.00">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label" style="font-size:0.78rem;">Currency</label>
                                <input type="text" maxlength="3" class="form-control form-control-sm text-uppercase" id="lockCurrency" placeholder="EUR">
                            </div>
                        </div>
                    </div>

                    {{--
                        The client's own ask: a manual price for this one marketplace,
                        that markup rules never overwrite -- and setting it here must
                        never change what the same product sells for anywhere else.
                        Distinct from "Value" above, which is a face value pinned for
                        matching, not a selling price.
                    --}}
                    <div class="mt-3 p-3 rounded" style="background:#f8fafc;border:1px solid #e2e8f0;">
                        <div class="fw-semibold mb-1" style="font-size:0.82rem;">Manual price override (optional)</div>
                        <div class="form-text mb-3" style="font-size:0.75rem;">
                            Set a fixed selling price for this product on <strong id="mapModalMarketplaceLabel">this marketplace</strong> only.
                            Markup rules are skipped for it, future syncs will not change it, and it has no effect on
                            any other marketplace this product is sold on. Leave blank to keep pricing it automatically.
                        </div>
                        <div class="row g-2">
                            <div class="col-md-6">
                                <label class="form-label" style="font-size:0.78rem;">Price</label>
                                <input type="number" step="0.01" min="0" class="form-control form-control-sm" id="manualPrice" placeholder="e.g. 19.99">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" style="font-size:0.78rem;">Currency</label>
                                <input type="text" maxlength="3" class="form-control form-control-sm text-uppercase" id="manualPriceCurrency" placeholder="EUR">
                            </div>
                        </div>
                    </div>

                    <label class="form-label fw-semibold mt-3" style="font-size:0.82rem;">Note (optional)</label>
                    <input type="text" class="form-control" id="mapNote"
                        placeholder="Why this mapping was chosen">

                    <div class="alert mt-3 mb-0"
                        style="background:rgba(245,158,11,0.07);border:1px solid rgba(245,158,11,0.2);border-radius:10px;font-size:0.8rem;">
                        Saving records the mapping. The product is published on its next sync, which is also what
                        refreshes its pricing and offer attributes.
                    </div>
                </div>
                <div class="modal-footer border-0">
                    <button class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                    <button class="btn btn-primary" id="saveMapping" disabled>Save Mapping</button>
                </div>
            </div>
        </div>
    </div>
@endsection

@push('scripts')
    <script>
        (function () {
            const routes = {
                candidates: @json(route('admin.match.reviews.candidates')),
                g2aCandidates: @json(route('admin.match.reviews.g2a-candidates')),
                store: @json(route('admin.match.reviews.override.store')),
                destroy: @json(route('admin.match.reviews.override.destroy')),
            };
            // This layout has no csrf-token meta tag; the rest of the admin panel
            // inlines the token the same way.
            const csrf = @json(csrf_token());

            const modalEl = document.getElementById('mapModal');
            const modal = new bootstrap.Modal(modalEl);
            const listEl = document.getElementById('candidateList');
            const searchEl = document.getElementById('candidateSearch');
            const saveBtn = document.getElementById('saveMapping');

            let selected = null;

            function post(url, body) {
                return fetch(url, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrf,
                        'Accept': 'application/json',
                    },
                    body: JSON.stringify(body),
                }).then(r => r.json());
            }

            function renderCandidates(items, marketplace) {
                if (!items.length) {
                    const market = (marketplace || 'g2g').toUpperCase();
                    listEl.innerHTML =
                        `<div class="p-3 text-muted" style="font-size:0.82rem;">No ${market} products found. The catalog is populated by the ${market} product sync.</div>`;
                    return;
                }
                listEl.innerHTML = items.map(c => `
                    <label class="d-flex align-items-center gap-2 px-3 py-2 border-bottom" style="cursor:pointer;font-size:0.83rem;">
                        <input type="radio" name="candidate" value="${c.product_id}" data-name="${c.product_name.replace(/"/g, '&quot;')}">
                        <span>${c.product_name}</span>
                    </label>`).join('');
            }

            // G2A's own cached catalogue, searched the same way as G2G's -- the
            // lead's own 10 Nov ask: "the product search in match reviews so Zak
            // can map against the full G2A catalogue". Before this, a G2A row's
            // picker searched G2G's catalogue (or nothing meaningful), and the
            // screen told the operator to skip it.
            function candidateRouteFor(marketplace) {
                return marketplace === 'g2a' ? routes.g2aCandidates : routes.candidates;
            }

            function updateCandidateLabels(marketplace) {
                const market = (marketplace || 'g2g').toUpperCase();
                document.getElementById('candidateSearchLabel').textContent = `Search ${market} products`;
                document.getElementById('candidateSearchHint').textContent =
                    `Searches ${market}'s own cached catalogue. If nothing comes up, it may not be synced locally yet.`;
            }

            function loadCandidates(term) {
                const marketplace = document.getElementById('mapModal').dataset.marketplace || 'g2g';

                fetch(`${candidateRouteFor(marketplace)}?q=${encodeURIComponent(term || '')}`, {
                        headers: { 'Accept': 'application/json' }
                    })
                    .then(r => r.json())
                    .then(res => renderCandidates(res.data || [], marketplace));
            }

            listEl.addEventListener('change', e => {
                if (e.target.name === 'candidate') {
                    selected = { id: e.target.value, name: e.target.dataset.name };
                    saveBtn.disabled = false;
                }
            });

            // A manual price alone is also a complete, valid save -- the client's
            // own ask: a G2A price should not require also pinning a G2G match
            // that has nothing to do with it. Enables the button the same way
            // picking a candidate does; the two are independent, not either/or.
            const manualPriceEl = document.getElementById('manualPrice');
            manualPriceEl.addEventListener('input', () => {
                if (manualPriceEl.value.trim() !== '') {
                    saveBtn.disabled = false;
                } else if (!selected) {
                    saveBtn.disabled = true;
                }
            });

            let searchTimer;
            searchEl.addEventListener('input', e => {
                clearTimeout(searchTimer);
                searchTimer = setTimeout(() => loadCandidates(e.target.value), 250);
            });

            const manualIdErrorEl = document.getElementById('manualIdError');

            const showManualIdError = message => {
                manualIdErrorEl.textContent = message;
                manualIdErrorEl.hidden = false;
            };

            const hideManualIdError = () => { manualIdErrorEl.hidden = true; };

            document.querySelectorAll('.btn-map').forEach(btn => {
                btn.addEventListener('click', () => {
                    document.getElementById('mapProductId').value = btn.dataset.productId;
                    document.getElementById('mapModalProduct').textContent = btn.dataset.productName;
                    document.getElementById('mapModal').dataset.marketplace = btn.dataset.marketplace || 'g2g';
                    document.getElementById('mapModalMarketplaceLabel').textContent =
                        (btn.dataset.marketplace || 'g2g').toUpperCase();
                    updateCandidateLabels(btn.dataset.marketplace || 'g2g');
                    document.getElementById('mapNote').value = '';
                    ['lockCategory','lockRegion','lockPlatform','lockValue','lockCurrency','manualPrice','manualPriceCurrency']
                        .forEach(id => { document.getElementById(id).value = ''; });
                    hideManualIdError();
                    selected = null;
                    saveBtn.disabled = true;
                    searchEl.value = '';
                    loadCandidates('');
                    modal.show();
                });
            });

            // OBSOLETE -- the "Manual G2G Product" paste-an-id-or-URL field this
            // wired up. Commented out alongside the Blade field above; see its own
            // comment for why. The save button now follows the search picker alone.
            //
            // const manualIdEl = document.getElementById('mapManualId');
            //
            // manualIdEl.addEventListener('input', () => {
            //     hideManualIdError();
            //     saveBtn.disabled = !manualIdEl.value.trim() && !selected;
            // });

            const lockedValue = id => {
                const v = document.getElementById(id).value.trim();
                return v === '' ? null : v;
            };

            saveBtn.addEventListener('click', () => {
                const manualPrice = lockedValue('manualPrice');

                if (!selected && !manualPrice) return;

                hideManualIdError();
                saveBtn.disabled = true;
                post(routes.store, {
                    product_id: parseInt(document.getElementById('mapProductId').value, 10),
                    marketplace: document.getElementById('mapModal').dataset.marketplace || 'g2g',
                    g2g_product_id: selected ? selected.id : null,
                    g2g_product_name: selected ? selected.name : null,
                    locked_category: lockedValue('lockCategory'),
                    locked_region: lockedValue('lockRegion'),
                    locked_platform: lockedValue('lockPlatform'),
                    locked_value: lockedValue('lockValue'),
                    locked_value_currency: lockedValue('lockCurrency'),
                    manual_price: lockedValue('manualPrice'),
                    manual_price_currency: lockedValue('manualPriceCurrency'),
                    note: document.getElementById('mapNote').value || null,
                }).then(res => {
                    if (res.status) {
                        modal.hide();
                        location.reload();
                        return;
                    }
                    showManualIdError(res.message || 'Could not save this mapping.');
                    saveBtn.disabled = false;
                }).catch(() => {
                    showManualIdError('Could not save this mapping. Check your connection and try again.');
                    saveBtn.disabled = false;
                });
            });

            document.querySelectorAll('.btn-unmap').forEach(btn => {
                btn.addEventListener('click', () => {
                    btn.disabled = true;
                    post(routes.destroy, { product_id: parseInt(btn.dataset.productId, 10) })
                        .then(res => { if (res.status) location.reload(); else btn.disabled = false; })
                        .catch(() => { btn.disabled = false; });
                });
            });
        })();
    </script>
@endpush
