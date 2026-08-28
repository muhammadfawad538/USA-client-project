<div class="card-header-custom d-flex justify-content-between align-items-center flex-wrap gap-4">

    <div class="d-flex align-items-center gap-3">
        <div class="header-icon-box">
            <i class="{{ $icon ?? 'bi bi-grid' }}"></i>
        </div>

        <div>
            <h5 class="mb-0 main-title">{{ $title }}</h5>
            <div class="sub-title">{{ $subtitle }}</div>
        </div>
    </div>

    <div class="d-flex align-items-center flex-wrap gap-2">
        @if (!empty($sync_selected))
            <button id="{{ $sync_selected_id }}" class="btn-add-lead d-none align-items-center gap-2">
                <i class="bi bi-arrow-repeat animate-spin-slow"></i>
                Sync Selected (<span id="selectedCount">0</span>)
            </button>
        @endif

        @if (!empty($show_import))
            <button id="{{ $import_id ?? 'btnImport' }}" class="btn-action-secondary">
                <span class="btn-text">
                    <i class="bi bi-download"></i>
                    Import
                </span>

                <span class="spinner-border spinner-border-sm d-none"></span>
            </button>

            <button id="btnStopImport" class="btn-action-danger d-none">
                <i class="bi bi-pause-circle"></i>
                Stop
            </button>
        @endif

        @if (!empty($show_export))
            <button id="{{ $export_id ?? 'btnExport' }}" class="btn-action-secondary">
                <i class="bi bi-upload"></i>
                Export
            </button>
        @endif

        @if (!empty($show_settings))
            <button class="btn-action-secondary btn-icon-only">
                <i class="bi bi-gear"></i>
            </button>
        @endif

        @if (!empty($show_refresh))
            <button id="btnRefreshTable" class="btn-action-secondary btn-icon-only">
                <i class="bi bi-arrow-clockwise"></i>
            </button>
        @endif

        @if (!empty($add_url))
            <a href="{{ $add_url }}" class="btn-add-lead d-flex align-items-center gap-2">
                <i class="bi bi-plus-lg"></i>
                {{ $add_text ?? 'Add New' }}
            </a>
        @endif

        @if (!empty($show_back))
            <a href="{{ $back_url ?? url()->previous() }}" class="btn-action-secondary">
                <i class="bi bi-arrow-left"></i> Back
            </a>
        @endif
    </div>
</div>
