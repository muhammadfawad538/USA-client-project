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
            <button class="btn btn-sm btn-success" id="bulkSync">Push Selected to G2G</button>
            <button type="button" class="btn btn-sm btn-link p-0" id="clearSelection">Clear selection</button>
            <span class="text-muted ms-auto" style="font-size:0.74rem;">
                Use the "Enable G2G" / "Enable G2A" checkboxes in the table header to enable selected products.
                G2A charges per offer created, so enabling there has a cost.
            </span>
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
                                <th class="py-3 text-center" style="width:150px;">
                                    <div class="form-check form-switch d-inline-flex align-items-center gap-1 m-0">
                                        <input type="checkbox" class="form-check-input" role="switch"
                                            id="enableAllG2G" title="Enable G2G for every selected product">
                                        <label for="enableAllG2G" class="form-check-label mb-0" style="cursor:pointer;">
                                            Enable G2G
                                        </label>
                                    </div>
                                </th>
                                <th class="py-3 text-center" style="width:150px;">
                                    <div class="form-check form-switch d-inline-flex align-items-center gap-1 m-0">
                                        <input type="checkbox" class="form-check-input" role="switch"
                                            id="enableAllG2A" title="Enable G2A for every selected product">
                                        <label for="enableAllG2A" class="form-check-label mb-0" style="cursor:pointer;">
                                            Enable G2A
                                        </label>
                                    </div>
                                </th>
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
            const selectionStatusUrl = @json(route('admin.marketplace.listings.selectionStatus'));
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

            /*
             * Whether the whole filtered dataset (not just this page) is selected.
             *
             * Fetching and diffing thousands of ids on every page load to prove this
             * would be needless traffic for something the app already knows the
             * moment it happens: this flag is set only when the "Select" header
             * itself was used to pull in the full filtered set, and cleared the
             * moment a row is manually unchecked -- the one action that can make it
             * false. Scoped to the filter (page number aside), so moving to another
             * filter never inherits a flag that describes a different dataset.
             */
            const SELECT_ALL_KEY = 'mp-listing-select-all-filter';

            function currentFilterKey() {
                const params = new URLSearchParams(window.location.search);
                params.delete('page');
                params.sort();
                return params.toString();
            }

            function markAllFilteredSelected() {
                try { localStorage.setItem(SELECT_ALL_KEY, currentFilterKey()); } catch (e) {}
            }

            function clearAllFilteredFlag() {
                try { localStorage.removeItem(SELECT_ALL_KEY); } catch (e) {}
            }

            function isAllFilteredSelected() {
                try { return localStorage.getItem(SELECT_ALL_KEY) === currentFilterKey(); } catch (e) { return false; }
            }

            function refreshBulkBar() {
                const n = selectedIds.size;
                countEl.textContent = n;
                bar.classList.toggle('d-none', n === 0);
                bar.classList.toggle('d-flex', n > 0);
                refreshEnableAllCheckboxes();
            }

            /*
             * The G2G/G2A header checkboxes reflect the *entire* selection, which can
             * span far more products than this page renders toggles for -- so this
             * asks the backend how many of the selected ids are already enabled,
             * rather than only inspecting whatever happens to be on screen. All
             * enabled -> checked. None -> unchecked. Some -> indeterminate. Disabled
             * entirely only when nothing at all is selected.
             */
            let enableAllRequestId = 0;

            function refreshEnableAllCheckboxes() {
                const headerG2G = document.getElementById('enableAllG2G');
                const headerG2A = document.getElementById('enableAllG2A');

                if (selectedIds.size === 0) {
                    [headerG2G, headerG2A].forEach(h => {
                        if (!h) return;
                        h.disabled = true;
                        h.checked = false;
                        h.indeterminate = false;
                    });
                    return;
                }

                [headerG2G, headerG2A].forEach(h => { if (h) h.disabled = false; });

                const requestId = ++enableAllRequestId;

                fetch(selectionStatusUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrf,
                        'Accept': 'application/json',
                    },
                    body: JSON.stringify({ product_ids: selected() }),
                })
                    .then(r => r.json())
                    .then(res => {
                        // A newer selection change has since superseded this request.
                        if (requestId !== enableAllRequestId) return;

                        [[headerG2G, res.g2g_enabled], [headerG2A, res.g2a_enabled]].forEach(([header, enabledCount]) => {
                            if (!header) return;
                            header.checked = res.total > 0 && enabledCount === res.total;
                            header.indeterminate = enabledCount > 0 && enabledCount < res.total;
                        });
                    })
                    .catch(() => {
                        // Leave the checkboxes enabled but do not claim a state that
                        // could not be confirmed.
                    });
            }

            /** Reflect the persisted selection, and whether it covers the whole
             * filtered dataset, onto this page's own checkboxes. */
            function applySelectionToPage() {
                const boxes = rowCheckboxes();
                boxes.forEach(c => { c.checked = selectedIds.has(parseInt(c.value, 10)); });

                if (selectAll) {
                    if (isAllFilteredSelected()) {
                        selectAll.checked = true;
                        selectAll.indeterminate = false;
                    } else {
                        const allOn = boxes.length > 0 && boxes.every(c => c.checked);
                        const noneOn = boxes.every(c => !c.checked);
                        selectAll.checked = allOn;
                        selectAll.indeterminate = !allOn && !noneOn;
                    }
                }
            }

            applySelectionToPage();
            refreshBulkBar();

            rowCheckboxes().forEach(c => c.addEventListener('change', () => {
                const id = parseInt(c.value, 10);
                if (c.checked) {
                    selectedIds.add(id);
                } else {
                    selectedIds.delete(id);
                    // The dataset is no longer fully selected the moment one row
                    // is dropped from it.
                    clearAllFilteredFlag();
                }
                saveSelection(selectedIds);
                applySelectionToPage();
                refreshBulkBar();
            }));

            /*
             * Checking the header selects every product matching the filters
             * currently applied above -- across every page, not just this one --
             * never everything regardless of filter. Unchecking it deselects
             * everything, since the header's whole job is "all" or "none" for the
             * current view.
             */
            if (selectAll) {
                selectAll.addEventListener('change', () => {
                    const checking = selectAll.checked;
                    selectAll.disabled = true;

                    if (!checking) {
                        selectedIds = new Set();
                        saveSelection(selectedIds);
                        clearAllFilteredFlag();
                        applySelectionToPage();
                        refreshBulkBar();
                        selectAll.disabled = false;
                        return;
                    }

                    fetch(filteredIdsUrl + window.location.search, {
                        headers: { 'Accept': 'application/json' },
                    })
                        .then(r => r.json())
                        .then(res => {
                            selectedIds = new Set((res.product_ids || []).map(id => parseInt(id, 10)));
                            saveSelection(selectedIds);
                            markAllFilteredSelected();
                            applySelectionToPage();
                            refreshBulkBar();
                            feedback.style.display = 'block';
                            feedback.textContent = `${res.count ?? selectedIds.size} product(s) selected.`;
                        })
                        .catch(() => {
                            feedback.style.display = 'block';
                            feedback.textContent = 'Could not select all filtered products.';
                            selectAll.checked = false;
                        })
                        .finally(() => { selectAll.disabled = false; });
                });
            }

            document.getElementById('clearSelection')?.addEventListener('click', () => {
                selectedIds = new Set();
                saveSelection(selectedIds);
                clearAllFilteredFlag();
                applySelectionToPage();
                refreshBulkBar();
            });

            /*
             * The header checkboxes are the enable/disable action itself, one per
             * marketplace, applied to whatever is currently selected — replacing the
             * old marketplace dropdown + separate Enable/Disable buttons, which the
             * client found did not match how they actually work through a filtered
             * batch. Reuses the same bulkToggle endpoint as before; only how it is
             * triggered from the UI has changed.
             */
            function wireEnableAllCheckbox(checkboxId, marketplace) {
                const checkbox = document.getElementById(checkboxId);
                if (!checkbox) return;

                checkbox.addEventListener('change', () => {
                    const ids = selected();
                    const enabling = checkbox.checked;

                    if (!ids.length) {
                        feedback.style.display = 'block';
                        feedback.textContent = 'Select products first.';
                        checkbox.checked = !enabling;
                        return;
                    }

                    /*
                     * Confirm before enabling, never before disabling. Creating offers is
                     * the action that costs money, and on G2A it costs per offer, so the
                     * number is put in front of the person clicking rather than left to
                     * appear on an invoice.
                     */
                    if (enabling) {
                        const cost = marketplace === 'g2a'
                            ? `\n\nG2A charges a fee for every offer created, so this will cost money.`
                            : '';
                        if (!confirm(`List ${ids.length} product(s) on ${marketplace.toUpperCase()}?${cost}`)) {
                            refreshEnableAllCheckboxes();
                            return;
                        }
                    }

                    checkbox.disabled = true;

                    fetch(bulkUrl, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'X-CSRF-TOKEN': csrf,
                            'Accept': 'application/json',
                        },
                        body: JSON.stringify({ product_ids: ids, marketplace: marketplace, enabled: enabling }),
                    })
                    .then(r => r.json())
                    .then(res => {
                        feedback.style.display = 'block';
                        feedback.textContent = res.message || 'Done.';
                        if (res.status) {
                            setTimeout(() => location.reload(), 900);
                        } else {
                            refreshEnableAllCheckboxes();
                        }
                    })
                    .catch(() => {
                        feedback.style.display = 'block';
                        feedback.textContent = 'That did not go through. Nothing was changed.';
                        refreshEnableAllCheckboxes();
                    });
                });
            }

            wireEnableAllCheckbox('enableAllG2G', 'g2g');
            wireEnableAllCheckbox('enableAllG2A', 'g2a');

            /*
             * Push, the one sync operation, moved here from the products screen.
             *
             * Pushing only touches listings already enabled for that marketplace. It
             * never enables anything, because enabling is the step that costs money
             * and it should stay a separate, deliberate click. This button only ever
             * pushes to G2G -- G2A has no push path yet, and the label says so.
             */
            document.getElementById('bulkSync')?.addEventListener('click', () => {
                const ids = selected();
                const marketplace = 'g2g';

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
                            refreshEnableAllCheckboxes();
                        })
                        .catch(() => {
                            input.checked = !wanted;
                            feedback.style.display = 'block';
                            feedback.style.color = '#ef4444';
                            feedback.textContent = 'Could not update the listing.';
                            refreshEnableAllCheckboxes();
                        })
                        .finally(() => { input.disabled = false; });
                });
            });
        })();
    </script>
@endpush
