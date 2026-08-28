document.addEventListener('DOMContentLoaded', function () {
    const btnPricing = document.getElementById('btnViewLivePricing');
    const modalElement = document.getElementById('livePricingModal');
    if (!modalElement) return;

    const pricingModal = new bootstrap.Modal(modalElement);
    let globallyCachedRecommendedPrice = 0;
    let originalHtml = btnPricing ? btnPricing.innerHTML : 'Check Competitor Rates';

    const btnApplyGlobal = document.getElementById('btnApplyLivePrice');
    if (btnApplyGlobal && typeof isUse !== 'undefined' && isUse === false) {
        btnApplyGlobal.style.setProperty('display', 'none', 'important');
    }

    function safeSetText(id, value) {
        const el = document.getElementById(id);
        if (el && value !== undefined && value !== null) el.textContent = value;
    }

    function safeCountUp(elId, targetValue, duration) {
        const el = document.getElementById(elId);
        if (!el) return;
        let target = parseFloat(targetValue);
        if (isNaN(target) || target <= 0) {
            el.textContent = "0.00";
            return;
        }
        let start = 0;
        let startTime = null;

        function step(ts) {
            if (!startTime) startTime = ts;
            let p = Math.min((ts - startTime) / duration, 1);
            let ease = 1 - Math.pow(1 - p, 3);
            el.textContent = (start + (target - start) * ease).toFixed(2);
            if (p < 1) requestAnimationFrame(step);
        }
        requestAnimationFrame(step);
    }

    function resetTriggerButton() {
        if (btnPricing) {
            btnPricing.disabled = false;
            btnPricing.innerHTML = originalHtml;
        }
    }

    modalElement.addEventListener('hidden.bs.modal', function () {
        resetTriggerButton();
    });

    function loadLivePricingData() {
        const streamContainer = document.getElementById('pricingStreamContainer');
        if (!streamContainer) return;

        streamContainer.innerHTML = `
            <div class="shimmer-row"></div>
            <div class="shimmer-row" style="animation-delay: 0.1s"></div>
        `;

        safeSetText('recVal', '0.00');
        safeSetText('lastVal', '0.00');

        if (!liveProductPricingUrl) {
            streamContainer.innerHTML = `<div class="text-center py-4 text-muted bg-white border rounded-3">Invalid pricing endpoint product mapping channel.</div>`;
            return;
        }

        fetch(liveProductPricingUrl, {
            method: 'GET',
            headers: {
                'X-Requested-With': 'XMLHttpRequest',
                'Accept': 'application/json'
            }
        })
            .then(response => response.json())
            .then(res => {
                if (!res.status) {
                    throw new Error(res.message || 'Surveillance platform returned an empty response channel.');
                }

                const payload = res.data;
                const activeCurrency = payload.currency || 'USD';

                safeSetText('recCurr', activeCurrency);
                safeSetText('lastCurr', activeCurrency);

                globallyCachedRecommendedPrice = parseFloat(payload.recommended_price || 0);
                safeCountUp('recVal', globallyCachedRecommendedPrice, 900);

                let rawLastPrice = 0;
                if (payload.last_transaction_price !== undefined && payload.last_transaction_price !== null) {
                    rawLastPrice = payload.last_transaction_price;
                } else if (payload.last_transaction_value !== undefined && payload.last_transaction_value !== null) {
                    rawLastPrice = payload.last_transaction_value;
                }

                let finalLastPrice = parseFloat(rawLastPrice);
                safeCountUp('lastVal', finalLastPrice, 900);

                streamContainer.innerHTML = '';

                if (payload.lowest_prices && payload.lowest_prices.length > 0) {
                    const maxPrice = Math.max(...payload.lowest_prices.map(o => o.unit_price)) || 1;

                    payload.lowest_prices.forEach((item, index) => {
                        let rankClass = 'rn';
                        let rankText = index + 1;
                        let colorClass = '';

                        if (index === 0) {
                            rankClass = 'r1'; rankText = '1st'; colorClass = 'c1';
                        } else if (index === 1) {
                            rankClass = 'r2'; rankText = '2nd'; colorClass = 'c2';
                        } else if (index === 2) {
                            rankClass = 'r3'; rankText = '3rd'; colorClass = 'c3';
                        }

                        let calculatedWidth = Math.round((item.unit_price / maxPrice) * 100);
                        if (calculatedWidth < 25) calculatedWidth = 25;

                        let delay = (0.35 + (index * 0.10)).toFixed(2);
                        let parsedPrice = parseFloat(item.unit_price).toFixed(2);

                        let useButtonHtml = '';
                        if (typeof isUse !== 'undefined' && isUse === true) {
                            useButtonHtml = `
                            <button type="button" class="btn btn-xs btn-light border font-semibold text-xs py-1 px-2 rounded-2 btn-apply-node-price" 
                                data-price="${parsedPrice}" style="font-size: 0.72rem; letter-spacing: -0.1px;">
                                <i class="ti ti-copy-check text-muted"></i> Use
                            </button>
                        `;
                        }

                        const rowHtml = `
                    <div class="crow visible" style="animation-delay: ${delay}s">
                        <span class="rank ${rankClass}">${rankText}</span>
                        <div class="ava" aria-hidden="true"><i class="ti ti-user"></i></div>
                        <span class="mname">${item.username}</span>
                        <div class="d-flex align-items-center gap-3">
                            <div class="price-col">
                                <span class="mprice ${colorClass}">${activeCurrency} ${parsedPrice}</span>
                                <div class="bar-wrap">
                                    <div class="bar-fill ${colorClass}" style="--bar-w: ${calculatedWidth}%; animation-delay: ${(parseFloat(delay) + 0.1).toFixed(2)}s"></div>
                                </div>
                            </div>
                            ${useButtonHtml}
                        </div>
                    </div>`;
                        streamContainer.insertAdjacentHTML('beforeend', rowHtml);
                    });

                    streamContainer.querySelectorAll('.btn-apply-node-price').forEach(btn => {
                        btn.addEventListener('click', function () {
                            applyPriceToForm(this.getAttribute('data-price'));
                        });
                    });

                } else {
                    streamContainer.innerHTML = `<div class="text-center py-4 text-muted bg-white border rounded-3">No active market competitor logs streaming.</div>`;
                }
            })
            .catch(err => {
                console.error(err);
                streamContainer.innerHTML = `
                <div class="text-center py-4 text-danger font-medium bg-light bg-opacity-25 rounded-3 border border-danger-subtle p-3">
                    <i class="ti ti-alert-triangle d-block mb-2 fs-3 text-danger"></i>
                    ${err.message || 'Marketplace network handshake dropped.'}
                </div>
            `;
            })
            .finally(() => {
                resetTriggerButton();
            });
    }

    window.initiateLivePricingFetch = function () {
        pricingModal.show();
        $('#recCurr').text('-');
        $('#lastCurr').text('-');
        setTimeout(loadLivePricingData, 150);
    };

    if (btnPricing) {
        btnPricing.addEventListener('click', function () {
            originalHtml = btnPricing.innerHTML;
            btnPricing.disabled = true;
            btnPricing.innerHTML = `<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span> Fetching...`;
            window.initiateLivePricingFetch();
        });
    }

    function applyPriceToForm(value) {
        if (typeof isUse !== 'undefined' && isUse === false) return;

        const priceInput = document.getElementById('retail_value');
        if (priceInput && value) {
            priceInput.value = parseFloat(value).toFixed(2);
            priceInput.classList.add('is-valid');
            setTimeout(() => priceInput.classList.remove('is-valid'), 2000);
            pricingModal.hide();
            resetTriggerButton();
        }
    }

    if (btnApplyGlobal) {
        btnApplyGlobal.addEventListener('click', function () {
            if (typeof isUse !== 'undefined' && isUse === true && globallyCachedRecommendedPrice > 0) {
                applyPriceToForm(globallyCachedRecommendedPrice);
            }
        });
    }
});