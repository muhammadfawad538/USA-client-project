@extends('layouts.admin')
@section('title', 'Marketplace Listings | DGVault')
@section('content')
    <div class="main-card">
        @include('admin.partials.page-header', [
            'icon' => 'bi bi-shop-window',
            'title' => 'Marketplace Listings',
            'subtitle' => 'Control which products go on sale on which marketplace. G2G and G2A are independent.',
        ])
    </div>

    <div class="container-fluid px-5 py-3">

        {{-- G2A charges for every offer created, so the cost of switching one on is
             stated plainly rather than left to be discovered. --}}
        <div class="alert d-flex align-items-start gap-3 mb-4"
            style="background: rgba(245,158,11,0.07); border: 1px solid rgba(245,158,11,0.22); border-radius: 12px;">
            <i class="bi bi-info-circle-fill" style="color:#f59e0b;font-size:1.1rem;"></i>
            <div style="font-size: 0.85rem; line-height: 1.55;">
                Enabling a marketplace here is what allows a product to be pushed there at the next sync. The two are
                completely separate — switching on G2G does nothing to G2A.
                <strong>G2A charges a fee for each offer created</strong> and takes a higher commission, so enable it
                deliberately, product by product.
            </div>
        </div>

        <div class="row g-3 mb-4">
            @foreach ([['On G2G', $counts['g2g'], '#3b82f6', 'g2g'], ['On G2A', $counts['g2a'], '#8b5cf6', 'g2a'], ['Total products', $counts['total'], '#64748b', 'all']] as [$label, $value, $colour, $key])
                <div class="col-12 col-md-4">
                    <a href="{{ route('admin.marketplace.listings.index', ['listed' => $key]) }}"
                        class="text-decoration-none">
                        <div class="card premium-neo-card h-100 shadow-none {{ $filter === $key ? 'border-primary' : '' }}">
                            <div class="card-body p-4">
                                <div style="font-size:1.5rem;font-weight:800;color:{{ $colour }};line-height:1;">
                                    {{ number_format($value) }}</div>
                                <div class="text-muted" style="font-size:0.78rem;font-weight:600;">{{ $label }}</div>
                            </div>
                        </div>
                    </a>
                </div>
            @endforeach
        </div>

        <form method="GET" class="d-flex gap-2 mb-4">
            <input type="hidden" name="listed" value="{{ $filter }}">
            <input type="text" name="q" value="{{ $search }}" class="form-control form-control-sm"
                placeholder="Search products by name" style="max-width:340px;">
            <select name="supplier" class="form-select form-select-sm" style="max-width:180px;">
                <option value="">All suppliers</option>
                @foreach ($suppliers as $key)
                    <option value="{{ $key }}" @selected($supplier === $key)>{{ ucfirst($key) }}</option>
                @endforeach
            </select>

            <select name="category" class="form-select form-select-sm" style="max-width:200px;">
                <option value="">All categories</option>
                @foreach ($categories as $key => $definition)
                    <option value="{{ $key }}" @selected($category === $key) title="{{ $definition['rule'] }}">
                        {{ $definition['label'] }}
                    </option>
                @endforeach
            </select>
            <select name="region" class="form-select form-select-sm" style="max-width:150px;">
                <option value="">All regions</option>
                @foreach ($regions as $code)
                    <option value="{{ $code }}" @selected($region === $code)>{{ strtoupper($code) }}</option>
                @endforeach
            </select>

            <button class="btn btn-sm btn-primary">Search</button>
            @if ($search || $supplier || $category || $region || $filter !== 'all')
                <a href="{{ route('admin.marketplace.listings.index') }}" class="btn btn-sm btn-light">Reset</a>
            @endif
        </form>

        <div class="card premium-neo-card shadow-none">
            <div class="card-body p-0">
                        {{--
            Bulk actions.

            Deliberately not an "enable everywhere" button. The client's constraint
            still holds: G2A charges a fee for every offer created, so a
            catalogue-wide switch-on spends money before anything has sold. This
            acts on the products actually ticked, and says what it will cost before
            it runs.
        --}}
        <div id="bulkBar" class="d-none align-items-center gap-2 flex-wrap mb-3 p-3 rounded"
            style="background:#f8fafc;border:1px solid #e2e8f0;">
            <span class="fw-semibold" style="font-size:0.82rem;">
                <span id="bulkCount">0</span> selected
            </span>
            <select id="bulkMarketplace" class="form-select form-select-sm" style="width:auto;">
                <option value="g2g">G2G</option>
                <option value="g2a">G2A</option>
            </select>
            <button class="btn btn-sm btn-primary" id="bulkEnable">Enable selected</button>
            <button class="btn btn-sm btn-outline-secondary" id="bulkDisable">Disable selected</button>
            <button class="btn btn-sm btn-success" id="bulkSync">Push Selected to G2G</button>
            <button type="button" class="btn btn-sm btn-link p-0" id="clearSelection">Clear selection</button>
            <span class="text-muted ms-auto" style="font-size:0.74rem;">
                G2A charges per offer created, so enabling there has a cost.
            </span>
        </div>

        {{--
            Selecting across pages. Checkboxes on a 25-row page cannot reach the
            ~9,000/~6,000 products the client needs to push in one run, so this
            fetches every id matching the filters actually applied above — never a
            catalogue-wide select-all with no filters.
        --}}
        <div class="d-flex align-items-center gap-2 mb-3" style="font-size:0.78rem;">
            <button type="button" class="btn btn-sm btn-outline-primary" id="selectAllFiltered">
                Select all {{ number_format($products->total()) }} filtered product(s)
            </button>
            <span class="text-muted">Selection is kept while you move between pages.</span>
        </div>

        <div class="mb-2">{{ $products->onEachSide(1)->links() }}</div>

<div class="table-responsive">
                    <table class="table align-middle mb-0">
                        <thead>
                            <tr style="font-size:0.7rem;text-transform:uppercase;letter-spacing:0.4px;color:#64748b;">
                                <th class="ps-4 py-3" style="width:36px;">
                                    <input type="checkbox" class="form-check-input" id="selectAllListings"
                                        title="Select every product on this page">
                                </th>
                                <th class="py-3">Product</th>
                                <th class="py-3 text-center" style="width:150px;">G2G</th>
                                <th class="py-3 text-center" style="width:150px;">G2A</th>
                                <th class="py-3 pe-4" style="width:220px;">Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($products as $product)
                                @php $byMarket = $product->marketplaceListings->keyBy('marketplace'); @endphp
                                <tr>
                                    <td class="ps-4 py-3">
                                        <input type="checkbox" class="form-check-input listing-select"
                                            value="{{ $product->id }}">
                                    </td>
                                    <td class="py-3">
                                        <div class="fw-bold text-dark" style="font-size:0.85rem;">{{ $product->name }}
                                        </div>
                                        <div class="text-muted" style="font-size:0.72rem;">
                                            {{ $product->region_code ? $product->region_code . ' · ' : '' }}
                                            {{ $product->face_value_amount ? number_format($product->face_value_amount, 2) . ' ' . strtoupper($product->face_value_currency ?? '') : '' }}
                                        </div>
                                    </td>
                                    @foreach (['g2g', 'g2a'] as $marketplace)
                                        @php $listing = $byMarket[$marketplace] ?? null; @endphp
                                        <td class="py-3 text-center">
                                            <div class="form-check form-switch d-inline-block m-0">
                                                <input class="form-check-input listing-toggle" type="checkbox"
                                                    role="switch" data-product="{{ $product->id }}"
                                                    data-marketplace="{{ $marketplace }}"
                                                    {{ $listing?->is_enabled ? 'checked' : '' }}>
                                            </div>
                                        </td>
                                    @endforeach
                                    <td class="py-3 pe-4">
                                        @foreach ($byMarket as $marketplace => $listing)
                                            @if ($listing->status !== \App\Models\MarketplaceListing::STATUS_NOT_LISTED)
                                                <div style="font-size:0.72rem;color:#64748b;">
                                                    {{ strtoupper($marketplace) }}: {{ $listing->status }}
                                                    @if ($listing->last_error)
                                                        <span class="text-danger">·
                                                            {{ Str::limit($listing->last_error, 40) }}</span>
                                                    @endif
                                                </div>
                                            @endif
                                        @endforeach
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="4" class="text-center py-5">
                                        <div class="fw-bold text-dark">No products match</div>
                                        <div class="text-muted" style="font-size:0.82rem;">Try a different search or
                                            filter.</div>
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="mt-3">{{ $products->onEachSide(1)->links() }}</div>

        <div id="toggleFeedback" class="mt-3" style="font-size:0.8rem;display:none;"></div>
    </div>
@endsection

@push('scripts')
    <script>
        (function () {
            const url = @json(route('admin.marketplace.listings.toggle'));
            const bulkUrl = @json(route('admin.marketplace.listings.bulk'));
            const syncUrl = @json(route('admin.marketplace.listings.sync'));
            const filteredIdsUrl = @json(route('admin.marketplace.listings.filteredIds'));
            const csrf = @json(csrf_token());
            const feedback = document.getElementById('toggleFeedback');

            /* ---------------- bulk selection ---------------- */

            /*
             * Selection persists in localStorage, scoped to this screen, because
             * pagination here is a full page reload, not an SPA — the checkboxes
             * on the DOM are gone on the next page. A Set survives that; keying it
             * per browser only (never sent anywhere but this screen's own
             * requests) is enough for what this is: one admin working through a
             * few thousand rows across several page loads.
             */
            const STORAGE_KEY = 'mp-listing-selection';

            function loadSelection() {
                try {
                    const raw = JSON.parse(localStorage.getItem(STORAGE_KEY) || '[]');
                    return new Set(Array.isArray(raw) ? raw : []);
                } catch (e) {
                    return new Set();
                }
            }

            function saveSelection(set) {
                try {
                    localStorage.setItem(STORAGE_KEY, JSON.stringify(Array.from(set)));
                } catch (e) {
                    // Storage can be unavailable (private mode, quota); the bulk bar
                    // still works for the current page in that case.
                }
            }

            let selectedIds = loadSelection();

            const bar = document.getElementById('bulkBar');
            const countEl = document.getElementById('bulkCount');
            const selectAll = document.getElementById('selectAllListings');
            const rowCheckboxes = () => Array.from(document.querySelectorAll('.listing-select'));

            const selected = () => Array.from(selectedIds);

            function refreshBulkBar() {
                const n = selectedIds.size;
                countEl.textContent = n;
                bar.classList.toggle('d-none', n === 0);
                bar.classList.toggle('d-flex', n > 0);
            }

            /** Reflect the persisted selection onto this page's own checkboxes. */
            function applySelectionToPage() {
                const boxes = rowCheckboxes();
                boxes.forEach(c => { c.checked = selectedIds.has(parseInt(c.value, 10)); });
                if (selectAll) {
                    selectAll.checked = boxes.length > 0 && boxes.every(c => c.checked);
                }
            }

            applySelectionToPage();
            refreshBulkBar();

            rowCheckboxes().forEach(c => c.addEventListener('change', () => {
                const id = parseInt(c.value, 10);
                if (c.checked) selectedIds.add(id); else selectedIds.delete(id);
                saveSelection(selectedIds);
                if (selectAll) {
                    const boxes = rowCheckboxes();
                    selectAll.checked = boxes.every(cb => cb.checked);
                }
                refreshBulkBar();
            }));

            if (selectAll) {
                selectAll.addEventListener('change', () => {
                    rowCheckboxes().forEach(c => {
                        c.checked = selectAll.checked;
                        const id = parseInt(c.value, 10);
                        if (selectAll.checked) selectedIds.add(id); else selectedIds.delete(id);
                    });
                    saveSelection(selectedIds);
                    refreshBulkBar();
                });
            }

            document.getElementById('clearSelection')?.addEventListener('click', () => {
                selectedIds = new Set();
                saveSelection(selectedIds);
                applySelectionToPage();
                refreshBulkBar();
            });

            /*
             * Select every product matching the filters currently applied above —
             * never everything regardless of filter. Merged into whatever is
             * already selected rather than replacing it, so switching filters to
             * pick up a second batch does not lose the first.
             */
            document.getElementById('selectAllFiltered')?.addEventListener('click', () => {
                const button = document.getElementById('selectAllFiltered');
                button.disabled = true;

                fetch(filteredIdsUrl + window.location.search, {
                    headers: { 'Accept': 'application/json' },
                })
                    .then(r => r.json())
                    .then(res => {
                        (res.product_ids || []).forEach(id => selectedIds.add(parseInt(id, 10)));
                        saveSelection(selectedIds);
                        applySelectionToPage();
                        refreshBulkBar();
                        feedback.style.display = 'block';
                        feedback.textContent = `${res.count ?? 0} filtered product(s) selected.`;
                    })
                    .catch(() => {
                        feedback.style.display = 'block';
                        feedback.textContent = 'Could not load the filtered product list.';
                    })
                    .finally(() => { button.disabled = false; });
            });

            function runBulk(enabled) {
                const ids = selected();
                const marketplace = document.getElementById('bulkMarketplace').value;

                if (!ids.length) return;

                /*
                 * Confirm before enabling, never before disabling. Creating offers is
                 * the action that costs money, and on G2A it costs per offer, so the
                 * number is put in front of the person clicking rather than left to
                 * appear on an invoice.
                 */
                if (enabled) {
                    const cost = marketplace === 'g2a'
                        ? `\n\nG2A charges a fee for every offer created, so this will cost money.`
                        : '';
                    if (!confirm(`List ${ids.length} product(s) on ${marketplace.toUpperCase()}?${cost}`)) return;
                }

                document.getElementById('bulkEnable').disabled = true;
                document.getElementById('bulkDisable').disabled = true;

                fetch(bulkUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrf,
                        'Accept': 'application/json',
                    },
                    body: JSON.stringify({ product_ids: ids, marketplace: marketplace, enabled: enabled }),
                })
                .then(r => r.json())
                .then(res => {
                    feedback.style.display = 'block';
                    feedback.textContent = res.message || 'Done.';
                    if (res.status) setTimeout(() => location.reload(), 900);
                    else {
                        document.getElementById('bulkEnable').disabled = false;
                        document.getElementById('bulkDisable').disabled = false;
                    }
                })
                .catch(() => {
                    feedback.style.display = 'block';
                    feedback.textContent = 'That did not go through. Nothing was changed.';
                    document.getElementById('bulkEnable').disabled = false;
                    document.getElementById('bulkDisable').disabled = false;
                });
            }

            document.getElementById('bulkEnable')?.addEventListener('click', () => runBulk(true));
            document.getElementById('bulkDisable')?.addEventListener('click', () => runBulk(false));

            /*
             * Push, the one sync operation, moved here from the products screen.
             *
             * Pushing only touches listings already enabled for that marketplace. It
             * never enables anything, because enabling is the step that costs money
             * and it should stay a separate, deliberate click.
             */
            document.getElementById('bulkSync')?.addEventListener('click', () => {
                const ids = selected();
                const marketplace = document.getElementById('bulkMarketplace').value;

                if (!ids.length) return;

                const button = document.getElementById('bulkSync');
                button.disabled = true;

                fetch(syncUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrf,
                        'Accept': 'application/json',
                    },
                    body: JSON.stringify({ product_ids: ids, marketplace: marketplace }),
                })
                .then(r => r.json().then(res => ({ ok: r.ok, res })))
                .then(({ ok, res }) => {
                    feedback.style.display = 'block';
                    feedback.textContent = res.message || (ok ? 'Queued.' : 'Nothing was pushed.');
                    button.disabled = false;
                })
                .catch(() => {
                    feedback.style.display = 'block';
                    feedback.textContent = 'That did not go through. Nothing was pushed.';
                    button.disabled = false;
                });
            });

            /* ---------------- single toggle ---------------- */

            document.querySelectorAll('.listing-toggle').forEach(input => {
                input.addEventListener('change', () => {
                    const wanted = input.checked;
                    input.disabled = true;

                    fetch(url, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': csrf,
                            'Accept': 'application/json',
                        },
                        body: JSON.stringify({
                            product_id: parseInt(input.dataset.product, 10),
                            marketplace: input.dataset.marketplace,
                            enabled: wanted,
                        }),
                    })
                        .then(r => r.json())
                        .then(res => {
                            feedback.style.display = 'block';
                            feedback.style.color = res.status ? '#10b981' : '#ef4444';
                            feedback.textContent = res.message ?? 'Could not update.';
                            if (!res.status) input.checked = !wanted;
                        })
                        .catch(() => {
                            input.checked = !wanted;
                            feedback.style.display = 'block';
                            feedback.style.color = '#ef4444';
                            feedback.textContent = 'Could not update the listing.';
                        })
                        .finally(() => { input.disabled = false; });
                });
            });
        })();
    </script>
@endpush
