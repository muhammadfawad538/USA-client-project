<div class="modal fade" id="bulkSyncModal" data-bs-backdrop="static" data-bs-keyboard="false" tabindex="-1"
    aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-md">
        <div class="modal-content dev-pipeline-modal">

            <div class="modal-header border-0 pt-4 px-4 pb-2">
                <div class="w-100 d-flex align-items-center justify-content-between">
                    <div class="d-flex align-items-center gap-3">
                        <div class="dev-pulse-dot" id="modalGlobalSpinner"></div>
                        <div>
                            <h5 class="dev-modal-title">Sync Deployment Engine</h5>
                            <p class="dev-modal-subtitle" id="syncProgressText">Listening to cluster socket updates...
                            </p>
                        </div>
                    </div>
                    <button type="button" class="dev-close-btn" data-bs-dismiss="modal" aria-label="Close"
                        id="btnCloseSyncModal" disabled>&times;</button>
                </div>
            </div>

            <div class="modal-body px-4 py-3">
                <div class="dev-metrics-widget mb-4">
                    <div class="d-flex justify-content-between align-items-center mb-1.5">
                        <span class="dev-meta-txt">DEPLOYMENT PROGRESS</span>
                        <span class="dev-counter" id="syncPercentBadge">0%</span>
                    </div>
                    <div class="dev-progress-track">
                        <div id="syncProgressBar" class="dev-progress-fill" style="width: 0%;"></div>
                    </div>
                </div>

                <div class="sync-items-container d-flex flex-column gap-2.5"
                    style="max-height: 380px; overflow-y: auto; padding-right: 2px;">
                </div>
            </div>

            <div class="modal-footer border-0 px-4 pb-4 pt-2">
                <button type="button" class="btn dev-btn-action w-100" data-bs-dismiss="modal" id="btnFinalClose"
                    style="display: none;">
                    Dismiss Deployment Window
                </button>
            </div>
        </div>
    </div>
</div>
