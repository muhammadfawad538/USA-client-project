initAdvancedFormValidation('#offerForm', {
    offer_title: {
        required: true,
        maxlength: 255
    },
    description: {
        required: true,
        minlength: 10
    },
    unit_price: {
        required: true,
        number: true,
        min: 0.01
    },
    api_qty: {
        required: true,
        digits: true,
        min: 0
    },
    min_qty: {
        required: true,
        digits: true,
        min: 1
    },
    low_stock_alert_qty: {
        required: true,
        digits: true,
        min: 0
    }
}, {
    offer_title: {
        required: "Offer title is required for G2G Marketplace placement.",
        maxlength: "Title cannot exceed 255 characters."
    },
    description: {
        required: "G2G API rejected: Description field may not be null.",
        minlength: "Please provide a detailed description (at least 10 characters)."
    },
    unit_price: {
        required: "Please enter a unit price.",
        min: "Price must be greater than 0."
    },
    api_qty: {
        required: "Stock quantity is required.",
        min: "Stock cannot be negative."
    }
});

document.addEventListener('DOMContentLoaded', function () {
    const selectContainer = document.getElementById('g2gTerritorySelect');
    const triggerBtn = selectContainer.querySelector('.g2g-select-trigger');
    const menuItems = selectContainer.querySelectorAll('.g2g-dropdown-item');
    const hiddenField = document.getElementById('territory_type_input');
    const activeLabel = document.getElementById('g2g_active_label');
    const countryBox = document.getElementById('g2gCountryBox');
    const arrowIcon = triggerBtn.querySelector('.ti-chevron-down');

    triggerBtn.addEventListener('click', function (event) {
        event.stopPropagation();
        selectContainer.classList.toggle('is-open');
        arrowIcon.style.transform = selectContainer.classList.contains('is-open') ?
            'rotate(180deg)' : 'rotate(0deg)';
    });

    menuItems.forEach(item => {
        item.addEventListener('click', function () {
            const targetValue = this.getAttribute('data-val');
            menuItems.forEach(i => i.classList.remove('is-selected'));
            this.classList.add('is-selected');

            hiddenField.value = targetValue;
            activeLabel.textContent = this.textContent.trim();
            selectContainer.classList.remove('is-open');
            arrowIcon.style.transform = 'rotate(0deg)';

            if (targetValue === 'global') {
                countryBox.classList.remove('is-visible');
            } else {
                countryBox.classList.add('is-visible');
            }
        });
    });

    document.addEventListener('click', function () {
        selectContainer.classList.remove('is-open');
        arrowIcon.style.transform = 'rotate(0deg)';
    });
});

document.addEventListener('DOMContentLoaded', function () {
    const selectContainer = document.getElementById('g2gCurrencyDropdown');
    const triggerBtn = selectContainer.querySelector('.g2g-curr-select-trigger');
    const menuItems = selectContainer.querySelectorAll('.g2g-curr-dropdown-item');
    const hiddenField = document.getElementById('selectedDynamicCurrency');
    const activeLabel = document.getElementById('g2g_curr_active_label');
    const arrowIcon = triggerBtn.querySelector('.ti-chevron-down');

    triggerBtn.addEventListener('click', function (event) {
        event.stopPropagation();
        selectContainer.classList.toggle('is-open');
        arrowIcon.style.transform = selectContainer.classList.contains('is-open') ?
            'rotate(180deg)' : 'rotate(0deg)';
    });

    menuItems.forEach(item => {
        item.addEventListener('click', function () {
            const targetValue = this.getAttribute('data-val');
            menuItems.forEach(i => i.classList.remove('is-selected'));
            this.classList.add('is-selected');

            hiddenField.value = targetValue;
            activeLabel.textContent = this.textContent.trim();
            selectContainer.classList.remove('is-open');
            arrowIcon.style.transform = 'rotate(0deg)';
        });
    });

    document.addEventListener('click', function () {
        selectContainer.classList.remove('is-open');
        arrowIcon.style.transform = 'rotate(0deg)';
    });

    const addBtn = document.getElementById('addCurrencyBtn');
    const container = document.getElementById('dynamicCurrencyContainer');
    const emptyState = document.getElementById('emptyCurrencyState');

    addBtn.addEventListener('click', function () {
        const selectedCurr = hiddenField.value;

        if (container.querySelector(`[data-currency="${selectedCurr}"]`)) {
            alert(`${selectedCurr} is already added to the matrix!`);
            return;
        }

        emptyState.classList.add('d-none');

        const rowHtml = `
                <div class="row g-3 mb-3 align-items-end currency-row" data-currency="${selectedCurr}">
                    <div class="col-md-3">
                        <label class="form-label saas-label">Currency</label>
                        <input type="text" name="other_currency[]" class="form-control saas-input text-uppercase saas-input-readonly" value="${selectedCurr}" readonly>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label saas-label">Specific Unit Price</label>
                        <input type="number" step="0.01" name="other_price[]" class="form-control saas-input" placeholder="0.00" required>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label saas-label">Wholesale Sync Map</label>
                        <input type="text" name="other_wholesale_currency[]" class="form-control saas-input text-uppercase saas-input-readonly" value="${selectedCurr}" readonly>
                    </div>
                    <div class="col-md-2 text-end">
                        <button type="button" class="btn-remove-currency w-100" onclick="removeCurrencyRow(this)">
                            <i class="ti ti-trash"></i> Remove
                        </button>
                    </div>
                </div>
            `;

        container.insertAdjacentHTML('beforeend', rowHtml);
    });
});

function removeCurrencyRow(button) {
    const row = button.closest('.currency-row');
    const container = document.getElementById('dynamicCurrencyContainer');
    const emptyState = document.getElementById('emptyCurrencyState');

    row.remove();

    if (container.children.length === 0) {
        emptyState.classList.remove('d-none');
    }
}