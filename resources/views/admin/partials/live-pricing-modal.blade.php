<div class="modal fade" id="livePricingModal" tabindex="-1" aria-hidden="true" style="z-index: 1060;">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content border-0">

            <div class="m-head">
                <div style="display:flex;align-items:center;gap:12px">
                    <div class="radar-wrap">
                        <div class="radar-bg" aria-hidden="true">
                            <i class="ti ti-radar"></i>
                        </div>
                    </div>
                    <div>
                        <p class="m-title">Live Market Surveillance</p>
                        <p class="m-sub">Real-time competitor order-book overview</p>
                    </div>
                </div>
                <button type="button"
                    class="border-0 bg-transparent text-secondary fs-4 shadow-none p-1 d-flex align-items-center justify-content-center rounded-3 hover-close"
                    data-bs-dismiss="modal" aria-label="Close"
                    style="width: 32px; height: 32px; transition: background 0.15s;">
                    <i class="ti ti-x"></i>
                </button>
            </div>

            <div class="m-body">
                <div class="scan-overlay">
                    <div class="scan-line"></div>
                </div>

                <div class="price-grid">
                    <div class="price-card accent-card">
                        <p class="p-label">Recommended Pricing</p>
                        <p class="p-val blue">
                            <span class="cur" id="recCurr">AUD</span><span id="recVal">0.00</span>
                        </p>
                    </div>
                    <div class="price-card success-card">
                        <p class="p-label">Last Transaction Value</p>
                        <p class="p-val green">
                            <span class="cur" id="lastCurr">AUD</span><span id="lastVal">0.00</span>
                        </p>
                    </div>
                </div>

                <div class="sec-row">
                    <span class="sec-txt">
                        <i class="ti ti-list-numbers" aria-hidden="true"></i>
                        Competitor Lowest Offer Nodes
                    </span>
                    <span class="live-pill"><span class="dot"></span>Live</span>
                </div>

                <div class="clist" id="pricingStreamContainer">
                </div>
            </div>

            <div class="m-foot">
                <span class="f-note">
                    <i class="ti ti-clock" aria-hidden="true"></i>
                    Updated just now
                </span>
                <button type="button" class="apply-btn" id="btnApplyLivePrice">
                    <i class="ti ti-bolt" aria-hidden="true"></i>
                    Apply Recommended Price
                </button>
            </div>
        </div>
    </div>
</div>
