(function ($) {
    const _state = {};
    window.initModernDataTable = function (config) {

        const tableId = config.tableId;
        const $table = $(tableId);
        const key = tableId;

        const userCols = config.colCount || $table.find('thead th').length || 8;
        const colCount = userCols;

        const defaultPageLen = config.pageLength || 10;

        _state[key] = {
            instance: null,
            searchTimer: null,
            colCount: colCount,
            initialized: false,
            idField: config.idField || 'id',
            pageLength: defaultPageLen,
            checkbox: config.checkbox || false,
            checkedIds: []
        };

        let columns = [...config.columns];
        columns = _withIndexColumn(columns);

        if (config.checkbox) {
            columns = _withCheckboxColumn(columns, config.idField || 'id');
        }

        columns = columns.map((col, index) => {
            /*
             * Default the column name to its data key.
             *
             * In server-side mode the name is what the database is asked to sort and
             * search on. This previously *disabled* search on any column without an
             * explicit name, which was all of them, so the search box did nothing at
             * all — typing simply reset the table to page one.
             *
             * Columns that are computed in PHP rather than selected from the database
             * declare `searchable: false` where they are defined, which is the only
             * place that knows which those are.
             */
            if (col.name === undefined && typeof col.data === 'string') {
                col.name = col.data;
            }

            /*
             * What survives when the table is too wide for the screen.
             *
             * This used to hand priority 1 to every column computed in PHP rather
             * than selected from the database, on the assumption that those were the
             * important ones. They are not: on the products screen those are the
             * supplier, price and status badges, and giving them top priority pushed
             * out the product's own name and the row's action buttons. A table where
             * you can see a price but not what it is for, and cannot click into it,
             * is not a usable table.
             *
             * What a row is, and what you can do about it, are what must never
             * collapse. Everything else folds into the expandable detail in the order
             * it is declared.
             */
            if (col.responsivePriority === undefined) {
                if (index === 0) {
                    col.responsivePriority = 1;
                } else if (col.data === 'action') {
                    col.responsivePriority = 2;
                }
            }
            return col;
        });
        _createTableControls($table.closest('.table-responsive-custom'), key, defaultPageLen);
        _showSkeleton(tableId, key, defaultPageLen);
        _initDataTable(key, tableId, config, columns);
        _bindEvents(key, tableId, config);

        window.__dtInstances = window.__dtInstances || {};
        window.__dtInstances[key] = () => _ajaxReload(key, tableId);

        return {
            reload: () => _ajaxReload(key, tableId),
            updateRow: (rowId, source) => _updateRow(key, tableId, rowId, source),
            deleteRow: (rowId) => _deleteRow(key, rowId),
            getInstance: () => _state[key].instance,

            getCheckedIds: () => {
                return _state[key].checkedIds || [];
            },

            clearCheckedIds: () => {
                _state[key].checkedIds = [];
                $(`${tableId} .row-chk, ${tableId} #selectAllRows`).prop('checked', false);
                $(`${tableId} tbody tr`).removeClass('row-selected-highlight');
            },

            syncCheckboxesWithMemory: function() {
                const checkedIds = _state[key].checkedIds || [];
                
                $(`${tableId} tbody .row-chk`).each(function() {
                    const val = $(this).val();
                    
                    if (checkedIds.includes(val)) {
                        $(this).prop('checked', true);
                        $(this).closest('tr').addClass('row-selected-highlight');
                    } else {
                        $(this).prop('checked', false);
                        $(this).closest('tr').removeClass('row-selected-highlight');
                    }
                });
                
                const totalChks = $(tableId).find('tbody .row-chk').length;
                const checkedChks = $(tableId).find('tbody .row-chk:checked').length;
                $(`${tableId} #selectAllRows`).prop('checked', totalChks === checkedChks && totalChks > 0);
            },

            setCheckedIds: (ids) => {
                _state[key].checkedIds = ids;
            }
        };
    };

    function _withCheckboxColumn(userColumns, idField) {
        const chkCol = {
            data: null,
            orderable: false,
            searchable: false,
            className: 'text-center dt-checkbox-col td-modern-chk',
            responsivePriority: 1,
            render: function (data, type, row) {
                const rowId = row[idField] || '';
                return `
                    <div class="modern-chk-container">
                        <input type="checkbox" value="${rowId}" class="modern-table-chk row-chk">
                        <label></label>
                    </div>`;
            }
        };
        return [chkCol, ...userColumns];
    }

    function _withIndexColumn(userColumns) {
        const indexCol = {
            data: null,
            orderable: false,
            searchable: false,
            className: 'dt-row-index text-center',
            responsivePriority: 2,
            render: function (data, type, row, meta) {
                const dt = meta.settings.oInstance.api();
                const pageInfo = dt.page.info();
                return pageInfo.start + meta.row + 1;
            }
        };
        return [indexCol, ...userColumns];
    }

    function _initDataTable(key, tableId, config, columns) {
        const ajaxConfig = typeof config.ajax === 'string'
            ? { url: config.ajax }
            : $.extend(true, {}, config.ajax);

        const originalDataFn = ajaxConfig.data;
        ajaxConfig.data = function (d) {
            if (_state[key].initialized) {
                const curLen = _state[key].instance
                    ? _state[key].instance.page.len()
                    : _state[key].pageLength;

                _showSkeleton(tableId, key, curLen);
            }

            if ($('#startDatePicker').length) {
                d.start_date = $('#startDatePicker').val();
            }

            if ($('#endDatePicker').length) {
                d.end_date = $('#endDatePicker').val();
            }

            if (typeof originalDataFn === 'function') {
                originalDataFn(d);
            }
        };
        _state[key].instance = $(tableId).DataTable({
            dom: 'rt',
            pageLength: _state[key].pageLength,
            ordering: true,

            /*
             * Paging, sorting and searching happen in the database.
             *
             * These were both false, which meant every table fetched its entire
             * dataset and paged through it in the browser. That survived a catalogue
             * of a thousand products and fell over at twenty thousand: the products
             * endpoint exhausted PHP's memory limit building a JSON array of every
             * row, so the table showed nothing at all. The client's target is fifty
             * thousand and up.
             *
             * The server side already supported this; nothing was asking for it.
             */
            processing: true,
            serverSide: config.serverSide !== false,

            responsive: true,
            ajax: ajaxConfig,
            columns: columns,

            drawCallback: function () {
                _state[key].initialized = true;
                if (window.productTable && typeof window.productTable.syncCheckboxesWithMemory === 'function') {
                    window.productTable.syncCheckboxesWithMemory();
                }
                _buildFooter(this.api(), tableId, key);
            },
            language: {
                emptyTable: '',
                zeroRecords: '',
                loadingRecords: ''
            }
        });
    }

    function _updateRow(key, tableId, rowId, source) {
        const dt = _state[key].instance;
        if (!dt) return;

        const idField = _state[key].idField;
        let targetRow = null;

        dt.rows().every(function () {
            const d = this.data();
            if (d && String(d[idField]) === String(rowId)) {
                targetRow = this;
                return false;
            }
        });

        if (!targetRow) {
            console.warn('[DataTable] updateRow: row with ' + idField + '=' + rowId + ' not found in current data.');
            return;
        }

        const promise = typeof source === 'string'
            ? $.ajax({ url: source, method: 'GET', dataType: 'json' })
                .then(function (res) {
                    return res && res.data ? res.data : res;
                })
            : Promise.resolve(source);

        promise
            .then(function (newRowData) {
                targetRow.data(newRowData).draw(false);
            })
            .catch(function (err) {
                console.error('[DataTable] updateRow failed:', err);
            });
    }

    function _deleteRow(key, rowId) {
        const dt = _state[key].instance;
        if (!dt) return;

        dt.rows().every(function () {
            const data = this.data();
            if (data && String(data.id) === String(rowId)) {
                this.remove();
                return false;
            }
        });

        dt.draw(false);
    }

    function _ajaxReload(key, tableId) {
        const dt = _state[key].instance;
        if (!dt) return;
        const curLen = _state[key].instance ? _state[key].instance.page.len() : _state[key].pageLength;
        _showSkeleton(tableId, key, curLen);
        dt.ajax.reload(null, false);
    }

    function _bindEvents(key, tableId, config) {
        const $wrapper = $(tableId).closest('.table-responsive-custom');
        $(tableId).on('change', '#selectAllRows', function () {
            const isChecked = $(this).is(':checked');
            const $rows = $(tableId).find('tbody tr:not(.skeleton-row)');

            _state[key].checkedIds = _state[key].checkedIds || [];

            if (isChecked) {
                $rows.each(function () {
                    const $row = $(this);
                    const $chk = $row.find('.row-chk');
                    const val = $chk.val();

                    // if (_state[key].checkedIds.length >= 10) {
                    //     $chk.prop('checked', false);
                    //     $row.removeClass('row-selected-highlight');
                    //     return;
                    // }

                    $chk.prop('checked', true);
                    $row.addClass('row-selected-highlight');
                    if (!_state[key].checkedIds.includes(val)) {
                        _state[key].checkedIds.push(val);
                    }
                });
            } else {
                $rows.each(function () {
                    const $row = $(this);
                    const $chk = $row.find('.row-chk');
                    const val = $chk.val();

                    $chk.prop('checked', false);
                    $row.removeClass('row-selected-highlight');
                    _state[key].checkedIds = _state[key].checkedIds.filter(id => id !== val);
                });
            }

            const totalChks = $(tableId).find('tbody .row-chk').length;
            const checkedChks = $(tableId).find('tbody .row-chk:checked').length;
            $(this).prop('checked', totalChks === checkedChks && totalChks > 0);

            $(document).trigger('vs:checkbox-updated');
        });

        $(tableId).on('change', '.row-chk', function () {
            const $chk = $(this);
            const $row = $chk.closest('tr');
            const val = $chk.val();
            _state[key].checkedIds = _state[key].checkedIds || [];
            if ($chk.is(':checked')) {
                $row.addClass('row-selected-highlight');
                if (!_state[key].checkedIds.includes(val)) {
                    _state[key].checkedIds.push(val);
                }
            } else {
                $row.removeClass('row-selected-highlight');
                _state[key].checkedIds = _state[key].checkedIds.filter(id => id !== val);
            }

            const totalChks = $(tableId).find('tbody .row-chk').length;
            const checkedChks = $(tableId).find('tbody .row-chk:checked').length;
            $(`${tableId} #selectAllRows`).prop('checked', totalChks === checkedChks && totalChks > 0);

            $(document).trigger('vs:checkbox-updated');
        });

        $wrapper.on('input', '.dt-search-input', function () {
            clearTimeout(_state[key].searchTimer);
            const val = $(this).val();
            _state[key].searchTimer = setTimeout(() => {
                const dt = _state[key].instance;
                if (!dt) return;
                const curLen = _state[key].instance ? _state[key].instance.page.len() : _state[key].pageLength;
                _showSkeleton(tableId, key, curLen);
                setTimeout(() => dt.search(val).draw(), 50);
            }, 500);
        });

        $wrapper.on('click', '.dt-rows-menu .dropdown-item', function (e) {
            e.preventDefault();
            $wrapper.find('.dt-rows-menu .dropdown-item').removeClass('active');
            $(this).addClass('active');
            const rows = parseInt($(this).data('value'));
            $wrapper.find('.dt-selected-text').text(rows + ' Rows');
            const dt = _state[key].instance;
            if (!dt) return;
            _showSkeleton(tableId, key, rows > 5 ? 4 : rows);
            setTimeout(() => dt.page.len(rows).draw(), 50);
        });

        $(document).on('click', '#btnRefreshTable', function () {
            _ajaxReload(key, tableId);
        });

        $wrapper.on('click', '.dt-filter-toggle', function () {
            const $drawer = $('#advancedFilterDrawer');
            $drawer.toggleClass('open');
            const isOpen = $drawer.hasClass('open');
            $(this).css({
                'background-color': isOpen ? '#e2ecf8' : '#f8fafc',
                'border-color': isOpen ? '#3b82f6' : '#e2e8f0'
            });
        });

        $(document).on('click', '#statusFilterMenu .dropdown-item, #typeFilterMenu .dropdown-item', function (e) {
            e.preventDefault();
            const $menu = $(this).closest('.dropdown-menu');
            $menu.find('.dropdown-item').removeClass('active');
            $(this).addClass('active');
            $menu.closest('.dropdown').find('.dropdown-toggle span').text($(this).data('value'));
            _ajaxReload(key, tableId);
        });

        _initDatePicker('#startDatePicker', key, tableId);
        _initDatePicker('#endDatePicker', key, tableId);

        $(document).on('click', '#btnClearFilters', function () {
            $('#status-filter-text').text('Select Status');
            $('#statusFilterMenu .dropdown-item').removeClass('active').first().addClass('active');
            $('#type-filter-text').text('Select Type');
            $('#typeFilterMenu .dropdown-item').removeClass('active').first().addClass('active');
            _clearFlatpickr('#startDatePicker');
            _clearFlatpickr('#endDatePicker');
            $wrapper.find('.dt-search-input').val('');
            const dt = _state[key].instance;
            if (!dt) return;
            const curLen = _state[key].instance ? _state[key].instance.page.len() : _state[key].pageLength;
            _showSkeleton(tableId, key, curLen);
            dt.search('').draw();
            dt.ajax.reload(null, false);
        });

        $wrapper.on('click', '.custom-page-btn:not(.disabled):not(.dots)', function () {
            const dt = _state[key].instance;
            if (!dt) return;
            const target = $(this).data('page');
            const pageLen = dt.page.len();
            _showSkeleton(tableId, key, pageLen > 5 ? 4 : pageLen);
            setTimeout(() => {
                if (target === 'prev') dt.page('previous').draw('page');
                else if (target === 'next') dt.page('next').draw('page');
                else dt.page(parseInt(target)).draw('page');
            }, 50);
        });
    }

    function _showSkeleton(tableId, key, rowCount) {
        rowCount = rowCount || 4;
        const cols = _state[key] ? _state[key].colCount : 8;

        $(tableId + ' tfoot').remove();

        let html = '';
        for (let i = 0; i < rowCount; i++) {
            let cells = '';
            for (let c = 0; c < cols; c++) {
                cells += `<td><span class="skeleton-loader"></span></td>`;
            }
            html += `<tr class="skeleton-row">${cells}</tr>`;
        }
        $(tableId + ' tbody').html(html);
    }

    function _buildFooter(api, tableId, key) {
        $(tableId + ' tfoot').remove();
        const info = api.page.info();
        const cols = _state[key].colCount;
        if (info.recordsDisplay === 0) {
            $(tableId + ' tbody').html(`
                <tr>
                    <td colspan="${cols}" class="p-0">
                        <div class="no-records-wrapper">
                            <div class="no-records-icon-box">
                                <div class="scanning-line"></div>
                                <div class="no-records-dots-container">
                                    <span></span><span></span><span></span>
                                </div>
                            </div>
                            <h4 class="no-records-title">No Records Found</h4>
                            <p class="no-records-subtitle">We're searching everywhere, but nothing came up.</p>
                        </div>
                    </td>
                </tr>`);
            return;
        }

        const infoHtml = `
            <div class="custom-entries-info">
                Showing <strong>${info.start + 1}</strong> to
                <strong>${info.end}</strong> of
                <strong>${info.recordsDisplay}</strong> entries
            </div>`;

        let paginationHtml = `<div class="custom-js-pagination">`;

        paginationHtml += info.page > 0
            ? `<button class="custom-page-btn" data-page="prev"><i class="bi bi-chevron-left"></i></button>`
            : `<button class="custom-page-btn disabled" disabled><i class="bi bi-chevron-left"></i></button>`;

        _buildPageArray(info.page, info.pages).forEach(p => {
            if (p === '...') {
                paginationHtml += `<button class="custom-page-btn dots" disabled>...</button>`;
            } else {
                const active = (p === info.page) ? 'active' : '';
                paginationHtml += `<button class="custom-page-btn ${active}" data-page="${p}">${p + 1}</button>`;
            }
        });

        paginationHtml += info.page < info.pages - 1
            ? `<button class="custom-page-btn" data-page="next"><i class="bi bi-chevron-right"></i></button>`
            : `<button class="custom-page-btn disabled" disabled><i class="bi bi-chevron-right"></i></button>`;

        paginationHtml += `</div>`;

        const controls = `<div class="d-flex justify-content-between align-items-center flex-wrap gap-3">${infoHtml}${paginationHtml}</div>`;

        /*
         * Paging controls above the table as well as below.
         *
         * With twenty-five rows on screen the buttons sat off the bottom of the
         * viewport, so moving through a long catalogue meant scrolling to the end
         * of every page first. The client asked for them at the top; keeping both
         * means neither end of a long table is a dead end.
         */
        const topId = (tableId.replace(/[^a-zA-Z0-9]/g, '')) + 'TopPager';
        $('#' + topId).remove();
        $(tableId).before(`<div id="${topId}" class="modern-table-toppager mb-2">${controls}</div>`);

        $(tableId).append(`
            <tfoot>
                <tr>
                    <td colspan="${cols}">
                        ${controls}
                    </td>
                </tr>
            </tfoot>`);
    }

    function _buildPageArray(current, total) {
        if (total <= 5) return Array.from({ length: total }, (_, i) => i);
        if (current <= 2) return [0, 1, 2, 3, '...', total - 1];
        if (current >= total - 3) return [0, '...', total - 4, total - 3, total - 2, total - 1];
        return [0, '...', current - 1, current, current + 1, '...', total - 1];
    }

    function _initDatePicker(selector, key, tableId) {
        if (!$(selector).length || typeof flatpickr === 'undefined') return;

        if ($(selector)[0]._flatpickr) {
            $(selector)[0]._flatpickr.destroy();
        }

        if (selector === '#startDatePicker') {
            flatpickr(selector, {
                dateFormat: 'd M Y',
                animate: true,
                onChange: function (selectedDates) {
                    const endPicker = $('#endDatePicker')[0]?._flatpickr;
                    if (selectedDates.length) {
                        const startDate = selectedDates[0];
                        $('#endDatePicker').prop('disabled', false);
                        if (endPicker) {
                            endPicker.set('minDate', startDate);
                            const currentEnd = endPicker.selectedDates[0];
                            if (currentEnd && currentEnd < startDate) {
                                endPicker.clear();
                            }
                        }
                    } else {
                        $('#endDatePicker').prop('disabled', true);
                        if (endPicker) {
                            endPicker.clear();
                            endPicker.set('minDate', null);
                        }
                    }
                    _ajaxReload(key, tableId);
                },
                onOpen: (_, __, inst) => $(inst.element).addClass('active'),
                onClose: (_, __, inst) => $(inst.element).removeClass('active')
            });
            return;
        }

        if (selector === '#endDatePicker') {
            $('#endDatePicker').prop('disabled', true);
            flatpickr(selector, {
                dateFormat: 'd M Y',
                animate: true,
                onChange: () => _ajaxReload(key, tableId),
                onOpen: (_, __, inst) => $(inst.element).addClass('active'),
                onClose: (_, __, inst) => $(inst.element).removeClass('active')
            });
            return;
        }
    }

    function _clearFlatpickr(selector) {
        const el = $(selector)[0];
        if (el && el._flatpickr) el._flatpickr.clear();
    }

    function _createTableControls($wrapper, key, defaultPageLen) {
        if ($wrapper.find('.filter-control-bar').length) return;
        defaultPageLen = defaultPageLen || 10;
        const rowOptions = [10, 25, 50, 100];
        const rowItems = rowOptions.map(n =>
            `<li><a class="dropdown-item${n === defaultPageLen ? ' active' : ''}" data-value="${n}"><span>${n} Rows</span><i class="bi bi-check-lg"></i></a></li>`
        ).join('');
        $wrapper.prepend(`
        <div class="filter-control-bar d-flex justify-content-between align-items-center flex-wrap gap-3"
             data-dt-key="${key}">
            <div class="d-flex align-items-center gap-2">
                <div class="dropdown">
                    <button class="btn row-select-btn dropdown-toggle" type="button" data-bs-toggle="dropdown">
                        <span class="dt-selected-text">${defaultPageLen} Rows</span>
                        <i class="bi bi-chevron-down arrow-icon small opacity-75"></i>
                    </button>
                    <ul class="dropdown-menu rows-menu-modern dt-rows-menu">
                        ${rowItems}
                    </ul>
                </div>
                <button class="btn-action-secondary dt-filter-toggle" style="padding:10px 16px;font-size:.88rem;">
                    <i class="bi bi-sliders text-dark"></i> Filter
                </button>
            </div>
            <div class="search-wrapper">
                <i class="bi bi-search"></i>
                <input type="text" class="w-100 search-input-modern dt-search-input" placeholder="Search...">
            </div>
        </div>`);
    }
})(jQuery);

$(document).ready(function () {
    $(document).on('vs:filter-changed', function () {
        Object.keys(window.__dtInstances || {}).forEach(function (key) {
            const fn = window.__dtInstances[key];
            if (typeof fn === 'function') fn();
        });
    });
});