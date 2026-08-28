/**
 * vs-dropdown.js — Virtual Scroll + Search Dropdown
 * ─────────────────────────────────────────────────
 * Lazy loads items on open, infinite scroll on scroll,
 * debounced search. Works alongside initModernDataTable.
 *
 * Fires a custom event  'vs:change'  on the toggle button
 * whenever selection changes — DataTable listens to this.
 *
 * Auto-init: scans [data-menu-id] on DOMContentLoaded.
 */

(function ($) {

    const PAGE_SIZE = 30;    // items per page
    const SEARCH_MS = 300;   // debounce ms

    // ─── Init all vs-dropdowns on the page ───────────────────────────────────
    function initAll() {
        $('.vs-dropdown').each(function () {
            initOne($(this));
        });
    }

    // ─── Init a single instance ───────────────────────────────────────────────
    function initOne($root) {

        if ($root.data('vs-init')) return;   // already done
        $root.data('vs-init', true);

        const menuId = $root.data('menu-id');
        const textId = $root.data('text-id');
        const placeholder = $root.data('placeholder');
        const ajaxUrl = $root.data('ajax-url') || null;

        const $btn = $root.find('.vs-dropdown-toggle');
        const $panel = $root.find('.vs-dropdown-panel');
        const $searchInp = $panel.find('.vs-search-input');
        const $list = $panel.find('.vs-list');
        const $loading = $panel.find('.vs-loading');
        const $empty = $panel.find('.vs-empty');
        const $textSpan = $('#' + textId);

        // Static data (non-ajax)
        let staticItems = [];
        const $staticData = $panel.find('.vs-static-data');
        if ($staticData.length) {
            try { staticItems = JSON.parse($staticData.text()); } catch (e) { }
        }

        // State
        let currentPage = 1;
        let currentQ = '';
        let isFetching = false;
        let hasMore = true;
        let selectedVal = null;
        let selectedLabel = null;
        let searchTimer = null;

        // ── Open / Close ──────────────────────────────────────────────────────
        $btn.on('click', function (e) {
            e.stopPropagation();
            const isOpen = $panel.is(':visible');
            closeAll();
            if (!isOpen) openPanel();
        });

        $(document).on('click.vsdropdown', function (e) {
            if (!$root.is(e.target) && $root.has(e.target).length === 0) {
                closePanel();
            }
        });

        function openPanel() {
            // Position panel below button
            $panel.css({ minWidth: $btn.outerWidth() }).show();
            $searchInp.val('').trigger('focus');
            resetAndLoad('');
        }

        function closePanel() {
            $panel.hide();
        }

        // ── Reset & first fetch ───────────────────────────────────────────────
        function resetAndLoad(q) {
            currentPage = 1;
            currentQ = q;
            hasMore = true;
            $list.empty();
            $empty.hide();
            loadPage();
        }

        // ── Load a page of items ──────────────────────────────────────────────
        function loadPage() {
            if (isFetching || !hasMore) return;
            isFetching = true;
            $loading.show();

            if (ajaxUrl) {
                // AJAX mode
                $.get(ajaxUrl, { q: currentQ, page: currentPage, per_page: PAGE_SIZE })
                    .done(function (res) {
                        // Accept: { data: [...], has_more: bool }
                        //      or: { data: { data: [...], last_page: N, current_page: N } }  (Laravel paginator)
                        let items = [];
                        let more = false;

                        if (res.data && Array.isArray(res.data)) {
                            items = res.data;
                            more = !!res.has_more;
                        } else if (res.data && res.data.data) {
                            items = res.data.data;
                            more = res.data.current_page < res.data.last_page;
                        } else if (Array.isArray(res)) {
                            items = res;
                            more = items.length >= PAGE_SIZE;
                        }

                        renderItems(items);
                        hasMore = more && items.length > 0;
                        currentPage++;
                    })
                    .fail(function () { $empty.text('Failed to load.').show(); })
                    .always(function () { $loading.hide(); isFetching = false; });
            } else {
                // Static mode — filter + paginate client-side
                const q = currentQ.toLowerCase();
                const all = q
                    ? staticItems.filter(i => String(i.label).toLowerCase().includes(q) || String(i.value).toLowerCase().includes(q))
                    : staticItems;
                const start = (currentPage - 1) * PAGE_SIZE;
                const slice = all.slice(start, start + PAGE_SIZE);
                renderItems(slice);
                hasMore = start + PAGE_SIZE < all.length;
                currentPage++;
                $loading.hide();
                isFetching = false;
            }
        }

        // ── Render items into list ────────────────────────────────────────────
        function renderItems(items) {
            if (items.length === 0 && currentPage === 1) {
                $empty.show();
                return;
            }
            $empty.hide();

            items.forEach(function (item) {
                const label = item.label || item.name || item.text || '';
                const value = item.value || item.id || '';
                const active = String(value) === String(selectedVal) ? ' active' : '';

                const $li = $(`
                    <li class="vs-item${active}" data-value="${value}" data-label="${label}">
                        ${active ? '<i class="bi bi-check2 vs-item-check"></i>' : ''}
                        ${escHtml(label)}
                    </li>`);

                $li.on('click', function () {
                    selectItem(value, label);
                });

                $list.append($li);
            });
        }

        // ── Select an item ────────────────────────────────────────────────────
        function selectItem(value, label) {

            selectedVal = value;
            selectedLabel = label;

            // Label button ma
            $textSpan.text(label);

            // Hidden input ma actual value
            $('#' + menuId).val(value);

            // Data attribute ma pan store
            $root.data('vs-selected-val', value);

            $list.find('.vs-item').each(function () {
                const isThis = String($(this).data('value')) === String(value);

                $(this).toggleClass('active', isThis);

                if (isThis && !$(this).find('.vs-item-check').length) {
                    $(this).prepend('<i class="bi bi-check2 vs-item-check"></i>');
                } else if (!isThis) {
                    $(this).find('.vs-item-check').remove();
                }
            });

            closePanel();

            $btn.trigger('vs:change', {
                value: value,
                label: label,
                menuId: menuId
            });
        }

        // ── Clear selection (called by btnClearFilters) ───────────────────────
        $root[0]._vsClear = function () {
            selectedVal = null;
            selectedLabel = null;
            $textSpan.text(placeholder);
            $list.find('.vs-item').removeClass('active').find('.vs-item-check').remove();
        };

        // ── Search input ──────────────────────────────────────────────────────
        $searchInp.on('input', function () {
            clearTimeout(searchTimer);
            const q = $(this).val().trim();
            searchTimer = setTimeout(function () {
                resetAndLoad(q);
            }, SEARCH_MS);
        });

        // ── Infinite scroll ───────────────────────────────────────────────────
        $list.on('scroll', function () {
            const el = this;
            if (el.scrollTop + el.clientHeight >= el.scrollHeight - 40) {
                loadPage();
            }
        });
    }

    // ── Close all open panels ─────────────────────────────────────────────────
    function closeAll() {
        $('.vs-dropdown-panel').hide();
    }

    // ── Escape HTML ───────────────────────────────────────────────────────────
    function escHtml(str) {
        return String(str)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;')
            .replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    // ── Public: get value of a vs-dropdown by menuId ──────────────────────────
    window.vsGetValue = function (menuId) {
        const $root = $('[data-menu-id="' + menuId + '"]').closest('.vs-dropdown');
        return $root.data('vs-selected-val') || null;
    };

    // ── Patch to expose selectedVal via data attr ─────────────────────────────
    $(document).on('vs:change', '.vs-dropdown-toggle', function (e, detail) {
        const $root = $(this).closest('.vs-dropdown');
        $root.data('vs-selected-val', detail.value);
    });

    // ── Hook into btnClearFilters ─────────────────────────────────────────────
    $(document).on('click', '#btnClearFilters', function () {
        $('.vs-dropdown').each(function () {
            if (typeof this._vsClear === 'function') this._vsClear();
            $(this).data('vs-selected-val', null);
        });
    });

    // ── Auto-init on DOM ready ────────────────────────────────────────────────
    $(document).ready(function () {
        initAll();
    });

    // Expose for dynamic use
    window.initVsDropdown = initAll;
    window.initVsDropdownOne = function (el) { initOne($(el)); };

})(jQuery);

/* ─────────────────────────────────────────────────────────────────────────────
   DataTable Integration Patch
   ─────────────────────────────────────────────────────────────────────────────
   Jyare koi vs-dropdown ma selection change thay, DataTable reload thay.
   modern-datatable.js na _bindEvents ma manually add karvanu nathi —
   ye patch automatically DataTable reload trigger kare chhe.

   Usage in modern-datatable config:
     vsFilters: ['brandFilterMenu', 'statusFilterMenu']   // menu IDs to watch
   ───────────────────────────────────────────────────── */

$(document).on('vs:change', '.vs-dropdown-toggle', function (e, detail) {
    // Find which DataTable is in the same page section
    // Try to find nearest table and trigger its ajax reload
    const $drawer = $(this).closest('#advancedFilterDrawer');
    if (!$drawer.length) return;

    // Trigger a custom event that modern-datatable.js listens to
    $(document).trigger('vs:filter-changed', detail);
});
