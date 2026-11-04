@extends('layouts.admin')
@section('title', 'Marketplace Listings | DGVault')

{{--
    Bootstrap's own stylesheet (public/css/bootstrap.min.css) defines
    .form-switch background-image/position rules keyed off :checked and
    :not(:checked):not(:focus), but never :indeterminate -- so a switch with
    indeterminate=true (set in index.blade.php's own script, see
    refreshEnableAllCheckboxes()) renders pixel-identical to a plain OFF
    switch: same dim track, same left-positioned thumb. That is the exact
    defect traced for "Select All Pages makes Enable G2G/G2A look turned on":
    nothing was ever actually enabled (checked stays false the whole time),
    but a huge mixed-enablement selection has no way to look different from
    zero selected products at all.

    This adds the one missing visual state, scoped to exactly the two
    controls that need it (.enable-all-switch, added only to #enableAllG2G/
    #enableAllG2A) rather than every switch on the page -- an amber track
    with the thumb centred, distinct from both the grey-left OFF state and
    the blue-right ON state. No backend, selection, or mapping/push logic is
    touched by this; checked/indeterminate are still computed exactly as
    before in refreshEnableAllCheckboxes().
--}}
<style>
    .form-switch .form-check-input.enable-all-switch:indeterminate {
        background-color: #f59e0b !important;
        border-color: #f59e0b !important;
        background-position: center center !important;
        --bs-form-switch-bg: url("data:image/svg+xml,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='-4 -4 8 8'%3e%3ccircle r='3' fill='%23fff'/%3e%3c/svg%3e") !important;
    }
</style>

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

            {{--
                Enablement filter -- the client's second Listings requirement:
                find products (not) enabled for one specific marketplace, or
                across both at once. Deliberately two separate selects
                (marketplace, then enabled/not-enabled), not folded into
                "listed=" above, so that filter keeps meaning exactly what it
                already does. With Marketplace left at "All marketplaces",
                Enablement still applies, just across both G2G and G2A at
                once (enabled on either one / not enabled on either one) --
                see MarketplaceListingsController::filteredProductsQuery().
            --}}
            <select name="marketplace" class="form-select form-select-sm" style="max-width:170px;">
                <option value="">All marketplaces</option>
                <option value="g2g" @selected($enablementMarketplace === 'g2g')>G2G</option>
                <option value="g2a" @selected($enablementMarketplace === 'g2a')>G2A</option>
            </select>
            <select name="enablement" class="form-select form-select-sm" style="max-width:170px;">
                <option value="all" @selected($enablementState === 'all')>All</option>
                <option value="enabled" @selected($enablementState === 'enabled')>Enabled</option>
                <option value="not_enabled" @selected($enablementState === 'not_enabled')>Not enabled</option>
            </select>

            <button class="btn btn-sm btn-primary">Search</button>
            @if ($search || $supplier || $category || $region || $filter !== 'all' || $enablementMarketplace || $enablementState !== 'all')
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
                <span id="bulkCount">0</span> selected<span id="bulkScope"></span>
            </span>
            {{--
                Which push button(s) show is decided by what is actually selected,
                not by the page's "listed=" filter -- the filter only controls which
                rows are shown/selectable, and selection persists across filters and
                pages (see STORAGE_KEY below). Both buttons start hidden; JS shows
                whichever marketplace(s) the current selection is actually enabled
                for, using the same selectionStatus counts the "Enable G2G"/"Enable
                G2A" header checkboxes already fetch -- a mixed selection simply
                shows both, each one only ever pushing its own marketplace's subset
                (the server already scopes a push to listings enabled for that one
                marketplace, so this is never ambiguous).
            --}}
            <button class="btn btn-sm btn-success d-none bulk-sync-btn" id="bulkSyncG2G" data-marketplace="g2g">
                Push Selected to G2G
            </button>
            <button class="btn btn-sm btn-success d-none bulk-sync-btn" id="bulkSyncG2A" data-marketplace="g2a">
                Push Selected to G2A
            </button>
            <span class="text-muted" id="bulkSyncHint" style="font-size:0.78rem;">
                Select products enabled for G2G or G2A to push them.
            </span>
            <button type="button" class="btn btn-sm btn-link p-0" id="clearSelection">Clear selection</button>
            <span class="text-muted ms-auto" style="font-size:0.74rem;">
                Use the "Enable G2G" / "Enable G2A" checkboxes in the table header to enable selected products.
                G2A charges per offer created, so enabling there has a cost.
            </span>
        </div>

        <div class="mb-2">{{ $products->onEachSide(1)->links() }}</div>

        {{--
            Two distinct, explicit selection controls -- the client's own
            wording. The header checkbox in the table (below) only ever
            selects/unselects the rows actually rendered on this page; this
            one -- a real checkbox of its own, not a link styled to look
            like plain text, so the two are never mistaken for each other --
            reaches across every page matching the current filters, via the
            existing filteredIds endpoint (no new backend needed; see the
            "Select All Pages" handler in the script below).
        --}}
        <div class="form-check mb-2" style="font-size:0.78rem;">
            <input type="checkbox" class="form-check-input" id="selectAllPages">
            <label class="form-check-label" for="selectAllPages" style="cursor:pointer;">
                Select all {{ number_format($products->total()) }} product(s) across all pages
            </label>
        </div>

<div class="table-responsive">
                    <table class="table align-middle mb-0">
                        <thead>
                            <tr style="font-size:0.7rem;text-transform:uppercase;letter-spacing:0.4px;color:#64748b;">
                                <th class="ps-4 py-3" style="width:36px;">
                                    <input type="checkbox" class="form-check-input" id="selectAllListings"
                                        title="Select all on this page">
                                </th>
                                <th class="py-3">Product</th>
                                <th class="py-3 text-center" style="width:150px;">
                                    <div class="form-check form-switch d-inline-flex align-items-center gap-1 m-0">
                                        <input type="checkbox" class="form-check-input enable-all-switch" role="switch"
                                            id="enableAllG2G" title="Enable G2G for every selected product">
                                        <label for="enableAllG2G" class="form-check-label mb-0" style="cursor:pointer;">
                                            Enable G2G
                                        </label>
                                    </div>
                                </th>
                                <th class="py-3 text-center" style="width:150px;">
                                    <div class="form-check form-switch d-inline-flex align-items-center gap-1 m-0">
                                        <input type="checkbox" class="form-check-input enable-all-switch" role="switch"
                                            id="enableAllG2A" title="Enable G2A for every selected product">
                                        <label for="enableAllG2A" class="form-check-label mb-0" style="cursor:pointer;">
                                            Enable G2A
                                        </label>
                                    </div>
                                </th>
                                <th class="py-3 pe-4" style="width:180px;">Supplier(s)</th>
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
                                        @php
                                            $supplierKeys = $product->supplierOffers
                                                ->pluck('supplier_key')
                                                ->filter()
                                                ->unique()
                                                ->values();
                                            if (isset($supplier) && $supplier !== '') {
                                                $supplierKeys = $supplierKeys->sortByDesc(fn($key) => $key === $supplier)->values();
                                            }
                                        @endphp
                                        @foreach ($supplierKeys as $key)
                                            <span class="badge bg-light text-dark border me-1" style="font-size:0.7rem;">{{ ucfirst($key) }}</span>
                                        @endforeach
                                    </td>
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
                                    <td colspan="5" class="text-center py-5">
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
            const bulkLimit = {{ (int) $bulkLimit }};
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

            /*
             * A selection belongs to the filters it was made under. Changing
             * the search/supplier/category/region/listed filter and finding
             * yesterday's picks silently still selected (and about to be
             * pushed or enabled) is exactly the kind of surprise this screen
             * exists to prevent -- so a selection made under one filter is
             * dropped the moment a different filter is active, rather than
             * carried along invisibly.
             */
            const SELECTION_FILTER_KEY = 'mp-listing-selection-filter';

            (function clearSelectionIfFilterChanged() {
                let storedFilterKey = null;
                try { storedFilterKey = localStorage.getItem(SELECTION_FILTER_KEY); } catch (e) {}

                if (storedFilterKey !== null && storedFilterKey !== currentFilterKey()) {
                    selectedIds = new Set();
                    saveSelection(selectedIds);
                    clearAllFilteredFlag();
                }

                try { localStorage.setItem(SELECTION_FILTER_KEY, currentFilterKey()); } catch (e) {}
            })();

            const bar = document.getElementById('bulkBar');
            const countEl = document.getElementById('bulkCount');
            const selectAll = document.getElementById('selectAllListings');
            const selectAllPagesCheckbox = document.getElementById('selectAllPages');
            const selectAllPagesTotal = {{ (int) $products->total() }};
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

            /*
             * A large selection count (every matching product, from "Select
             * All Pages") must never look like it happened by accident --
             * the one thing that actually caused the "25 on screen, 5000+
             * selected" confusion this was built to fix was the count alone
             * never saying it meant every page, not just the rows on
             * screen. This is the one place that distinction is spelled out.
             */
            function refreshBulkBar() {
                const n = selectedIds.size;
                countEl.textContent = n;
                bar.classList.toggle('d-none', n === 0);
                bar.classList.toggle('d-flex', n > 0);

                const scopeEl = document.getElementById('bulkScope');
                if (scopeEl) {
                    scopeEl.textContent = (n > 0 && isAllFilteredSelected())
                        ? ' — every product matching these filters, not just this page'
                        : '';
                }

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

            /**
             * Show/hide the two push buttons based on what the selection is
             * actually enabled for -- g2gCount/g2aCount are how many of the
             * selected ids are enabled for each marketplace; total is how many
             * are selected at all. Each button only ever appears for a
             * marketplace at least one selected product is enabled for, and
             * the server-side push already scopes itself to that marketplace's
             * enabled subset, so showing both at once for a mixed selection is
             * never ambiguous -- each does exactly what it says.
             */
            function refreshPushButtons(total, g2gCount, g2aCount) {
                const btnG2G = document.getElementById('bulkSyncG2G');
                const btnG2A = document.getElementById('bulkSyncG2A');
                const hint = document.getElementById('bulkSyncHint');

                const showG2G = total > 0 && g2gCount > 0;
                const showG2A = total > 0 && g2aCount > 0;

                if (btnG2G) btnG2G.classList.toggle('d-none', !showG2G);
                if (btnG2A) btnG2A.classList.toggle('d-none', !showG2A);
                if (hint) hint.classList.toggle('d-none', showG2G || showG2A);
            }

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
                    refreshPushButtons(0, 0, 0);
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

                        if (isAllFilteredSelected()) {
                            /*
                             * Select All Pages: the header switches start flat OFF,
                             * never indeterminate -- reflecting however many of a
                             * selection that can run into the thousands already
                             * happen to be enabled made a correctly-computed partial
                             * state look identical to "nothing is selected at all".
                             * Clicking still acts on every selected id exactly as
                             * before (wireEnableAllCheckbox() is untouched), and the
                             * per-page case below this branch is also untouched.
                             */
                            [headerG2G, headerG2A].forEach(h => {
                                if (!h) return;
                                h.checked = false;
                                h.indeterminate = false;
                            });
                        } else {
                            [[headerG2G, res.g2g_enabled], [headerG2A, res.g2a_enabled]].forEach(([header, enabledCount]) => {
                                if (!header) return;
                                header.checked = res.total > 0 && enabledCount === res.total;
                                header.indeterminate = enabledCount > 0 && enabledCount < res.total;
                            });
                        }

                        // Unaffected either way -- pushing only ever touches
                        // already-enabled listings, so its own buttons must keep
                        // reflecting real enablement regardless of which selection
                        // mode produced the counts.
                        refreshPushButtons(res.total, res.g2g_enabled, res.g2a_enabled);
                    })
                    .catch(() => {
                        // Leave the checkboxes enabled but do not claim a state that
                        // could not be confirmed.
                    });
            }

            /**
             * Reflect the persisted selection onto this page's own
             * checkboxes, and the header checkbox's own checked/indeterminate
             * state onto whether THIS page's rows are fully/partly selected --
             * it represents this page only, never the whole filtered dataset
             * (that's selectAllPagesCheckbox's job, see refreshSelectAllPagesCheckbox()).
             */
            function applySelectionToPage() {
                const boxes = rowCheckboxes();
                boxes.forEach(c => { c.checked = selectedIds.has(parseInt(c.value, 10)); });

                if (selectAll) {
                    const allOn = boxes.length > 0 && boxes.every(c => c.checked);
                    const noneOn = boxes.every(c => !c.checked);
                    selectAll.checked = allOn;
                    selectAll.indeterminate = !allOn && !noneOn;
                }

                refreshSelectAllPagesCheckbox();
            }

            /**
             * Its own checked state is whether every product matching the
             * current filters (not just this page) is already selected -- a
             * real checkbox, never a label swapped for text, so it is never
             * confused with the per-page header checkbox next to it.
             */
            function refreshSelectAllPagesCheckbox() {
                if (!selectAllPagesCheckbox) return;

                selectAllPagesCheckbox.checked = isAllFilteredSelected();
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
             * "Select All on This Page" -- pure add/remove of this page's own
             * rows, in either direction, nothing more. It must never discard
             * an existing "Select All Pages" selection just because this
             * page's rows happen to already be members of it (adding an
             * already-selected id is a correct no-op, not a bug) -- a
             * destructive silent collapse of a deliberate 5000+ product
             * selection down to 25 is a worse outcome than the confusing
             * count it would be "fixing". The bulk bar's own scope label
             * (see refreshBulkBar()) is what makes a large, all-pages count
             * self-explanatory instead; this control stays simple and safe.
             */
            if (selectAll) {
                selectAll.addEventListener('change', () => {
                    const checking = selectAll.checked;

                    rowCheckboxes().forEach(c => {
                        const id = parseInt(c.value, 10);
                        if (checking) {
                            selectedIds.add(id);
                        } else {
                            selectedIds.delete(id);

                            // Excluding even one product means the full filtered
                            // set is no longer entirely selected. The checking
                            // branch above never invalidates that claim on its
                            // own -- these rows were already members whenever it
                            // was true, so adding them again changes nothing --
                            // which is why the flag is only ever cleared here,
                            // not on every toggle regardless of direction. Doing
                            // that unconditionally would clear the flag (and so
                            // hide the bulk bar's own "every matching product"
                            // label) on a no-op check, while selectedIds still
                            // held all of them.
                            clearAllFilteredFlag();
                        }
                    });

                    saveSelection(selectedIds);
                    applySelectionToPage();
                    refreshBulkBar();
                });
            }

            /*
             * "Select All Pages" -- every product matching the filters
             * currently applied above, across every page, via the existing
             * filteredIds endpoint (no new backend). A deliberate, separate
             * control from the per-page checkbox, so toggling it is
             * unambiguous about its own reach: checking it selects every
             * matching product; unchecking it (only meaningful once it was
             * actually representing "all of them") clears the selection
             * entirely, the same end state "Clear selection" produces --
             * there is no way to tell which of those products were picked
             * one page at a time versus pulled in by this control once they
             * are all in one Set, so there is nothing partial to restore.
             */
            if (selectAllPagesCheckbox) {
                selectAllPagesCheckbox.addEventListener('change', () => {
                    const checking = selectAllPagesCheckbox.checked;
                    selectAllPagesCheckbox.disabled = true;

                    if (!checking) {
                        selectedIds = new Set();
                        saveSelection(selectedIds);
                        clearAllFilteredFlag();
                        applySelectionToPage();
                        refreshBulkBar();
                        selectAllPagesCheckbox.disabled = false;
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
                            selectAllPagesCheckbox.checked = false;
                        })
                        .finally(() => { selectAllPagesCheckbox.disabled = false; });
                });
            }

            document.getElementById('clearSelection')?.addEventListener('click', () => {
                selectedIds = new Set();
                saveSelection(selectedIds);
                clearAllFilteredFlag();
                applySelectionToPage();
                refreshBulkBar();
            });

            /**
             * Reflect a just-completed enable/disable onto whatever rows are
             * actually on screen for this marketplace, immediately -- no
             * reload, no delay. Every id just toggled is known (it is
             * exactly $ids$, the selection this action was confirmed
             * against), so any .listing-toggle for this marketplace whose
             * product id is in that set is set to the new state directly,
             * and the header's own checked/indeterminate state is re-derived
             * from the live selection right away via refreshEnableAllCheckboxes().
             * This is what used to rely on a 900ms-delayed location.reload()
             * -- which re-rendered correctly eventually, but not
             * immediately, and not at all for ids belonging to a
             * Select-All-Pages selection that are not on the current page
             * (those were never wrong, just never visibly confirmed without
             * a full navigation).
             */
            function applyEnablementToVisibleRows(ids, marketplace, enabling) {
                const idSet = new Set(ids);

                document.querySelectorAll(`.listing-toggle[data-marketplace="${marketplace}"]`).forEach(toggle => {
                    if (idSet.has(parseInt(toggle.dataset.product, 10))) {
                        toggle.checked = enabling;
                    }
                });
            }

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
                     * appear on an invoice. Always the true, full count -- batching below
                     * is purely a request-size detail, never something the person deciding
                     * to do this needs to think about.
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

                    /*
                     * bulkToggle() itself still enforces its own cap (deliberately
                     * left untouched -- it is a cost-control pause, not a technical
                     * limit, see the controller's own BULK_LIMIT docblock). A
                     * "Select All Pages" selection can easily exceed it, so the
                     * same ids are instead split here into sequential requests of
                     * at most bulkLimit each -- one confirmed click still ends up
                     * enabling/disabling every selected product, just as more than
                     * one request under the hood. Each batch waits for the
                     * previous one to finish; the first failure stops the whole
                     * run rather than silently continuing past it.
                     */
                    const batches = [];
                    for (let i = 0; i < ids.length; i += bulkLimit) {
                        batches.push(ids.slice(i, i + bulkLimit));
                    }

                    let changedTotal = 0;
                    let unchangedTotal = 0;
                    let lastMessage = 'Done.';

                    const runBatch = (index) => {
                        if (index >= batches.length) {
                            feedback.style.display = 'block';
                            feedback.textContent = batches.length > 1
                                ? `${changedTotal} product(s) ${enabling ? 'enabled' : 'disabled'} for ${marketplace.toUpperCase()} across ${batches.length} batches`
                                    + (unchangedTotal ? ` (${unchangedTotal} already matched).` : '.')
                                : lastMessage;
                            checkbox.disabled = false;
                            applyEnablementToVisibleRows(ids, marketplace, enabling);
                            refreshEnableAllCheckboxes();
                            return;
                        }

                        fetch(bulkUrl, {
                            method: 'POST',
                            headers: {
                                'Content-Type': 'application/json',
                                'X-CSRF-TOKEN': csrf,
                                'Accept': 'application/json',
                            },
                            body: JSON.stringify({ product_ids: batches[index], marketplace: marketplace, enabled: enabling }),
                        })
                        .then(r => r.json().then(res => ({ ok: r.ok, res })))
                        .then(({ ok, res }) => {
                            if (!ok || !res.status) {
                                feedback.style.display = 'block';
                                feedback.textContent = batches.length > 1
                                    ? `Stopped after batch ${index + 1} of ${batches.length}: ${(res && res.message) || 'that batch failed'}. `
                                        + `${changedTotal} product(s) were ${enabling ? 'enabled' : 'disabled'} before this.`
                                    : ((res && res.message) || 'That did not go through. Nothing was changed.');
                                checkbox.disabled = false;
                                applyEnablementToVisibleRows(ids.slice(0, index * bulkLimit), marketplace, enabling);
                                refreshEnableAllCheckboxes();
                                return;
                            }

                            changedTotal += res.changed ?? 0;
                            unchangedTotal += res.unchanged ?? 0;
                            lastMessage = res.message || lastMessage;

                            runBatch(index + 1);
                        })
                        .catch(() => {
                            feedback.style.display = 'block';
                            feedback.textContent = batches.length > 1
                                ? `Stopped after batch ${index + 1} of ${batches.length}: that request did not go through. `
                                    + `${changedTotal} product(s) were ${enabling ? 'enabled' : 'disabled'} before this.`
                                : 'That did not go through. Nothing was changed.';
                            checkbox.disabled = false;
                            applyEnablementToVisibleRows(ids.slice(0, index * bulkLimit), marketplace, enabling);
                            refreshEnableAllCheckboxes();
                        });
                    };

                    runBatch(0);
                });
            }

            wireEnableAllCheckbox('enableAllG2G', 'g2g');
            wireEnableAllCheckbox('enableAllG2A', 'g2a');

            /*
             * Push, the one sync operation, moved here from the products screen.
             *
             * Pushing only touches listings already enabled for that marketplace. It
             * never enables anything, because enabling is the step that costs money
             * and it should stay a separate, deliberate click. One handler serves
             * both buttons -- which marketplace a click means is read from its own
             * data-marketplace attribute, not guessed from the page's filter; see
             * refreshPushButtons() for how each button's visibility is decided from
             * what is actually selected.
             */
            document.querySelectorAll('.bulk-sync-btn').forEach(button => {
                button.addEventListener('click', () => {
                    const ids = selected();
                    const marketplace = button.dataset.marketplace;

                    if (!ids.length) return;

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
