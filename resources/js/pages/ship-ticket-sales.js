class TicketSalesSystem {
    constructor() {
        this.currentPackages = [];
        this.paymentIndex = 0;
        this.coPassengerIndex = 0;
        this.draftSaveTimeout = null;
        this.isRestoringDraft = false;
        this.selectors = this.initializeSelectors();
        this.constants = this.initializeConstants();
        this.init();
    }

    //  INITIALIZATION 
    init() {
        const initialize = async () => {
            window.ticketSaleSaved = document.getElementById('ticketForm')?.dataset.ticketSaleSaved === '1';
            this.clearDraftAfterSuccessfulSubmit();
            this.setupEventListeners();
            this.setupRefundAdjustment();
            await this.restoreDraft();
            await this.restoreRefundAdjustment();
            this.setupPageValidations();
            this.calculateAll();
            this.toggleReturnJourneySection();
        };

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initialize, { once: true });

            return;
        }

        initialize();
    }

    setupPageValidations() {
        this.setupReturnDateValidation();
        this.setupDiscountValidation();
        this.setupBirthDateValidation();
    }

    setupRefundAdjustment() {
        const container = document.getElementById('refundAdjustment');
        if (!container) return;
        this.refundOptions = new Map();
        const checkbox = document.getElementById('adjustFromRefund');
        const select = document.getElementById('refund_id');
        const amount = document.getElementById('refund_adjustment_amount');
        checkbox.addEventListener('change', () => {
            this.toggleRefundAdjustment(checkbox.checked);
            if (checkbox.checked) this.loadRefundAdjustments();
        });
        select.addEventListener('change', () => {
            const refund = this.refundOptions.get(select.value);
            amount.value = refund ? Math.min(Number(refund.available_amount), Number(this.getValue('total_payable')) || 0).toFixed(2) : '';
            amount.max = refund ? String(refund.available_amount) : '';
            document.getElementById('refundAdjustmentBalance').textContent = refund
                ? `Available balance: ${Number(refund.available_amount).toFixed(2)} (after deductions and old sale due)`
                : 'Select an approved refund.';
            this.updateRefundAdjustmentPayment();
        });
        amount.addEventListener('input', () => this.updateRefundAdjustmentPayment());
    }

    toggleRefundAdjustment(enabled) {
        document.getElementById('adjustFromRefund').checked = enabled;
        document.getElementById('refundAdjustmentFields').classList.toggle('hidden', !enabled);
        ['refund_id', 'refund_adjustment_amount'].forEach(id => {
            const field = document.getElementById(id);
            field.disabled = !enabled;
            field.required = enabled;
            if (!enabled) field.value = '';
        });
        this.updateRefundAdjustmentPayment();
    }

    async loadRefundAdjustments(refundId = '') {
        const container = document.getElementById('refundAdjustment');
        const select = document.getElementById('refund_id');
        const status = document.getElementById('refundAdjustmentBalance');
        const requestId = (this.refundSearchRequestId || 0) + 1;
        this.refundSearchRequestId = requestId;
        status.textContent = 'Loading refunds...';
        const url = new URL(container.dataset.url, window.location.origin);
        try {
            const response = await fetch(url, { headers: { Accept: 'application/json' } });
            if (!response.ok) throw new Error('Unable to load refunds.');
            const payload = await response.json();
            if (requestId !== this.refundSearchRequestId) return;
            const previous = select.value;
            this.refundOptions = new Map(payload.data.map(refund => [String(refund.id), refund]));
            select.replaceChildren(new Option('Select a refund', ''));
            payload.data.forEach(refund => {
                const option = new Option(`#${refund.id} / Sale #${refund.sales_id} - ${refund.customer_name} (${refund.customer_mobile}) - ${Number(refund.available_amount).toFixed(2)}${refund.can_adjust ? '' : ' - Awaiting approval'}`, String(refund.id));
                option.disabled = !refund.can_adjust;
                select.add(option);
            });
            const selected = this.refundOptions.get(String(refundId || previous));
            select.value = selected?.can_adjust ? String(selected.id) : '';
            select.dispatchEvent(new Event('change'));
            if (!payload.data.length) status.textContent = 'No refunds with an available balance found.';
        } catch (error) {
            if (requestId !== this.refundSearchRequestId) return;
            select.replaceChildren(new Option('Select a refund', ''));
            select.dispatchEvent(new Event('change'));
            status.textContent = 'Unable to load refunds. Uncheck and check Adjust from refund to retry.';
        }
    }

    async restoreRefundAdjustment() {
        const container = document.getElementById('refundAdjustment');
        if (!container) return;
        let fields = {};
        try { fields = JSON.parse(this.getStoredDraft() || '{}').fields || {}; } catch {}
        const refundId = container.dataset.refundId || fields.refund_id;
        const amount = container.dataset.amount || fields.refund_adjustment_amount;
        if (refundId) {
            this.isRestoringDraft = true;
            this.toggleRefundAdjustment(true);
            await this.loadRefundAdjustments(refundId);
            if (document.getElementById('refund_id').value && amount) {
                document.getElementById('refund_adjustment_amount').value = amount;
            }
            this.updateRefundAdjustmentPayment();
            this.isRestoringDraft = false;
        }
    }

    refundAdjustmentAmount() {
        const select = document.getElementById('refund_id');
        return select && !select.disabled && select.value
            ? Math.max(Number(document.getElementById('refund_adjustment_amount').value) || 0, 0) : 0;
    }

    updateRefundAdjustmentPayment() {
        const preview = document.getElementById('refundAdjustmentPayment');
        if (preview) preview.textContent = this.refundAdjustmentAmount() > 0
            ? `Refund Adjusted: ${this.refundAdjustmentAmount().toFixed(2)}` : '';
        this.calculatePaymentTotals();
        this.saveDraftSoon();
    }

    setupReturnDateValidation() {
        const departureDate = document.getElementById('journey_date');
        const returnDate = document.getElementById('return_date');
        const today = new Date().toISOString().slice(0, 10);

        const syncMinimum = () => {
            if (!departureDate || !returnDate) {
                return;
            }

            returnDate.min = departureDate.value || today;

            if (returnDate.value && returnDate.value < returnDate.min) {
                returnDate.value = '';
            }
        };

        departureDate?.addEventListener('change', syncMinimum);
        syncMinimum();
    }

    setupDiscountValidation() {
        const form = document.getElementById('ticketForm');
        const TicketValue = document.getElementById('ticket_value');
        const discount = document.getElementById('discount_amount');
        const error = document.getElementById('discount-error');

        const validate = () => {
            const ticketValue = Number(TicketValue?.value || 0);
            const discountValue = Number(discount?.value || 0);
            const invalid = discountValue > ticketValue;

            discount.max = ticketValue.toFixed(2);
            discount.setCustomValidity(invalid ? 'Discount Amount cannot exceed Total Ticket Value.' : '');
            error.textContent = invalid ? 'Discount Amount cannot exceed Total Ticket Value.' : '';
            error.classList.toggle('hidden', !invalid);
            discount.classList.toggle('border-red-500', invalid);

            return !invalid;
        };

        TicketValue?.addEventListener('input', validate);
        discount?.addEventListener('input', validate);
        form?.addEventListener('submit', (event) => {
            if (!validate()) {
                event.preventDefault();
                discount.focus();
            }
        });
        validate();
    }

    setupBirthDateValidation() {
        const form = document.getElementById('ticketForm');
        const maximumBirthDate = new Date();
        maximumBirthDate.setFullYear(maximumBirthDate.getFullYear() - 18);
        const maximumDate = maximumBirthDate.toISOString().slice(0, 10);
        const selector = 'input[name="date_of_birth"], input[name^="co_passengers["][name$="][date_of_birth]"]';

        const validate = (input) => {
            const invalid = input.value !== '' && input.value > maximumDate;
            input.setCustomValidity(invalid ? 'Passenger must be at least 18 years old.' : '');
            input.classList.toggle('border-red-500', invalid);

            let error = input.parentElement.querySelector('.birth-date-error');
            if (!error && invalid) {
                error = document.createElement('p');
                error.className = 'birth-date-error mt-1 text-sm text-red-600';
                input.parentElement.appendChild(error);
            }

            if (error) {
                error.textContent = invalid ? 'Passenger must be at least 18 years old.' : '';
                error.classList.toggle('hidden', !invalid);
            }

            return !invalid;
        };

        form?.addEventListener('input', (event) => {
            if (event.target.matches(selector)) {
                event.target.setCustomValidity('');
                event.target.classList.remove('border-red-500');
                event.target.parentElement.querySelector('.birth-date-error')?.classList.add('hidden');
            }
        });
        form?.addEventListener('focusout', (event) => {
            if (event.target.matches(selector)) {
                validate(event.target);
            }
        });
        form?.addEventListener('submit', (event) => {
            const valid = [...form.querySelectorAll(selector)].map(validate).every(Boolean);

            if (!valid) {
                event.preventDefault();
                form.querySelector('.border-red-500')?.focus();
            }
        });
        form?.querySelectorAll(selector).forEach(validate);
    }

    initializeSelectors() {
        return {
            elements: {
                reviewButton: '#reviewButton',
                shipSelect: '#ship_id',
                returnDate: '#return_date',
                mobileField: '[name="customer_mobile"]',
                whatsappField: '[name="whatsapp"]',
                whatsappUsernameField: '[name="whatsapp_username"]',
                sameAsMobileCheckbox: '#sameAsMobileCheckbox',
                TicketValue: '#ticket_value',
                receivedAmount: '#received_amount',
                otherFee: '#other_fee',
                discountAmount: '#discount_amount',
                totalTickets: '#total_tickets',
                totalPayable: '#total_payable',
                dueAmount: '#due_amount',
                departureContainer: '#departureTicketCategoriesContainer',
                returnContainer: '#returnTicketCategoriesContainer',
                noDepartureMessage: '#noDepartureCategoriesMessage',
                noReturnMessage: '#noReturnCategoriesMessage',
                coPassengersWrapper: '#coPassengersWrapper',
                addCoPassengerBtn: '#addCoPassengerBtn',
                coPassengerInfo: '#coPassengerInfo',
                paymentInfoWrapper: '#paymentInfoWrapper',
                addPaymentInfo: '#addPaymentInfo',
                resetDraftButton: '#resetDraftButton',
                reviewModal: '#reviewModal',
                reviewContent: '#reviewContent',
            },
            classes: {
                ticketQuantity: '.ticket-quantity',
                paymentEntry: '.payment-entry',
                paymentMethodSelect: '.payment-method-select',
                paymentAmountInput: '.payment-amount-input',
                removePaymentBtn: '.removePaymentBtn',
                coPassenger: '.co-passenger',
                removeCoPassengerBtn: '.removeCoPassengerBtn'
            }
        };
    }

    initializeConstants() {
        return {
            DRAFT_KEY: "ship_ticket_sale_create_draft",
            MOBILE_REGEX: /^01[2-9]\d{8}$/,
            FIELD_LABELS: {
                customer_name: "Customer Name",
                customer_mobile: "Mobile Number",
                whatsapp: "Whatsapp Number",
                whatsapp_username: "WhatsApp Username",
                date_of_birth: "Date Of Birth",
                nid: "NID",
                email: "Email",
                address: "Full Address",
                sales_source_id: "Sales Source",
                ship_id: "Ship Name",
                journey_date: "Departure Date",
                return_date: "Return Date",
                company_id: "Company Name",
                ticket_value: "Total Ticket Price",
                other_fee: "Other Fee",
                discount_amount: "Discount Amount",
                total_payable: "Total Payable",
                received_amount: "Received Amount",
                bftn_pending_amount: "BFTN Pending",
                due_amount: "Due Amount",
                bftn_status: "BFTN Status",
                bftn_issue_datetime: "BFTN Issue Date & Time",
                issued_date: "Issued Date",
                sold_by: "Sold By",
                ticket_count: "Total Tickets",
                remark1: "Remark 1",
                remark2: "Remark 2",
            },
            REQUIRED_FIELDS: [
                { name: "customer_name", label: "Customer Name" },
                { name: "customer_mobile", label: "Mobile Number" },
                { name: "sales_source_id", label: "Sales Source" },
                { name: "ship_id", label: "Ship Name" },
                { name: "ticket_value", label: "Total Ticket Value" },
                { name: "company_id", label: "Company Name" },
                { name: "sold_by", label: "Sold By" }
            ]
        };
    }

    //  EVENT HANDLERS 
    setupEventListeners() {
        try {
            this.setupCalculationListeners();
            this.setupFormValidationListeners();
            this.setupMainActionListeners();
            this.setupShipAndJourneyListeners();
            this.setupMobileAndWhatsAppListeners();
            this.setupOfficeCollectionToggle();
            this.initializeComponents();
            this.setupDraftPersistence();
        } catch (error) {
            console.error('Error setting up event listeners:', error);
            this.showNotification('Error initializing form. Please refresh the page.', 'error');
        }
    }

    setupCalculationListeners() {
        this.addEventListener('ticket_value', 'input', () => this.calculateAll());
        this.addEventListener('received_amount', 'input', () => this.calculateDue());
        this.addEventListener('other_fee', 'input', () => this.calculateAll());
        this.addEventListener('discount_amount', 'input', () => this.calculateAll());
    }

    setupFormValidationListeners() {
        document.querySelectorAll("input, select, textarea").forEach((field) => {
            field.addEventListener("input", () => this.clearFieldError(field));
        });
    }

    setupOfficeCollectionToggle() {
        const checkboxes = ['collect_from_office', 'collect_from_coxsbazar']
            .map(id => document.getElementById(id)).filter(Boolean);
        const addressWrapper = document.getElementById('addressFieldWrapper');
        const address = document.getElementById('address');

        if (!checkboxes.length || !addressWrapper || !address) return;

        this.updateCollectionAddress = () => {
            const officeCollection = checkboxes.some(checkbox => checkbox.checked);
            addressWrapper.classList.toggle('hidden', officeCollection);
            address.required = !officeCollection;
            const courier = document.getElementById('delivery_by_sundarban');
            if (courier) { courier.disabled = officeCollection; if (officeCollection) courier.checked = false; }
            if (officeCollection) this.clearFieldError(address);
        };

        checkboxes.forEach(checkbox => checkbox.addEventListener('change', () => {
            if (checkbox.checked) {
                checkboxes.filter(other => other !== checkbox).forEach(other => { other.checked = false; });
            }
            this.updateCollectionAddress();
        }));
        this.updateCollectionAddress();
    }

    setupMainActionListeners() {
        this.addEventListener('reviewButton', 'click', () => this.handleReviewClick());
        this.addEventListener('resetDraftButton', 'click', () => this.resetDraftForm());
        this.addEventListener('cancelDraftButton', 'click', () => this.cancelDraft());
        this.setupFormSubmitGuard();
    }

    cancelDraft() {
        this.removeDraft();
        window.location.assign('/ship-ticket-sales');
    }

    setupFormSubmitGuard() {
        const form = this.getElement('#ticketForm');
        if (!form) return;

        form.addEventListener('submit', () => {
            const submitBtn = document.querySelector('button[form="ticketForm"]');
            if (submitBtn) {
                submitBtn.disabled = true;
                submitBtn.classList.add('opacity-50', 'cursor-not-allowed');
            }
        });
    }

    setupDraftPersistence() {
        const form = this.getElement('#ticketForm');
        if (!form) return;

        form.addEventListener('input', () => this.saveDraftSoon());
        form.addEventListener('change', () => this.saveDraftSoon());
    }

    clearDraftAfterSuccessfulSubmit() {
        if (window.ticketSaleSaved) {
            this.removeDraft();
        }
    }

    saveDraftSoon() {
        if (this.isRestoringDraft) return;

        clearTimeout(this.draftSaveTimeout);
        this.draftSaveTimeout = setTimeout(() => this.saveDraft(), 250);
    }

    saveDraft() {
        const form = this.getElement('#ticketForm');
        if (!form || this.isRestoringDraft) return;

        const fields = {};
        new FormData(form).forEach((value, key) => {
            if (key !== '_token') {
                fields[key] = value;
            }
        });

        const sameAsMobileCheckbox = this.getElement(this.selectors.elements.sameAsMobileCheckbox);
        const draft = {
            fields,
            sameAsMobile: sameAsMobileCheckbox?.checked || false,
        };

        this.storeDraft(draft);
    }

    async restoreDraft() {
        const rawDraft = this.getStoredDraft();
        if (!rawDraft) return;

        let draft = null;
        try {
            draft = JSON.parse(rawDraft);
        } catch (error) {
            console.error('Invalid ticket sale draft:', error);
            this.removeDraft();
            return;
        }

        this.isRestoringDraft = true;

        try {
            const fields = draft.fields || {};
            this.restoreSimpleFields(fields);
            this.updateCollectionAddress?.();

            const sameAsMobileCheckbox = this.getElement(this.selectors.elements.sameAsMobileCheckbox);
            if (sameAsMobileCheckbox) {
                sameAsMobileCheckbox.checked = Boolean(draft.sameAsMobile);
                if (sameAsMobileCheckbox.checked) {
                    this.handleSameAsMobileCheckbox();
                }
            }

            if (fields.ship_id) {
                await this.loadTicketCategories();
                this.restoreNamedFields(fields, 'ticket_categories[');
                this.calculateTotalTickets();
                this.calculateTicketValue();
                this.updateCoPassengerRows();
            }

            this.restorePaymentMethods(fields);
            this.restoreCoPassengers(fields);
            this.restoreNamedFields(fields, 'payment_methods[');
            this.restoreNamedFields(fields, 'co_passengers[');
            this.calculatePaymentTotals();
            this.calculateAll();
        } finally {
            this.isRestoringDraft = false;
        }
    }

    restoreSimpleFields(fields) {
        Object.entries(fields).forEach(([name, value]) => {
            if (
                name.startsWith('ticket_categories[') ||
                name.startsWith('payment_methods[') ||
                name.startsWith('co_passengers[')
            ) {
                return;
            }

            if (['collect_from_office', 'collect_from_coxsbazar', 'delivery_by_sundarban'].includes(name)) {
                const checkbox = document.getElementById(name);
                if (checkbox) checkbox.checked = value === '1';
                return;
            }

            const field = this.getFormField(name);
            if (field && field.type !== 'file') {
                field.value = value;
            }
        });
    }

    restoreNamedFields(fields, prefix) {
        Object.entries(fields).forEach(([name, value]) => {
            if (!name.startsWith(prefix)) return;

            const field = this.getFormField(name);
            if (field && field.type !== 'file') {
                if (field.type === 'checkbox') {
                    field.checked = value === '1';
                } else {
                    field.value = value;
                }
                field.dispatchEvent(new Event('input', { bubbles: true }));
                field.dispatchEvent(new Event('change', { bubbles: true }));
            }
        });
    }

    restorePaymentMethods(fields) {
        const wrapper = this.getElement(this.selectors.elements.paymentInfoWrapper);
        if (!wrapper) return;

        this.removeDynamicRows(wrapper, this.selectors.classes.paymentEntry);
        this.paymentIndex = 0;

        const indexes = this.extractFieldIndexes(fields, 'payment_methods');
        const lastIndex = indexes.length > 0 ? indexes[indexes.length - 1] : 0;
        const rowsToAdd = Math.max(1, lastIndex + 1);

        for (let i = 0; i < rowsToAdd; i++) {
            this.addPaymentEntry(wrapper);
        }
    }

    restoreCoPassengers(fields) {
        const wrapper = this.getElement(this.selectors.elements.coPassengersWrapper);
        if (!wrapper) return;

        const indexes = this.extractFieldIndexes(fields, 'co_passengers');
        let currentRows = wrapper.querySelectorAll(this.selectors.classes.coPassenger).length;

        while (currentRows < indexes.length) {
            this.addCoPassengerField(wrapper);
            currentRows++;
        }
    }

    extractFieldIndexes(fields, groupName) {
        const indexes = new Set();
        const pattern = new RegExp(`^${groupName}\\[(\\d+)\\]`);

        Object.keys(fields).forEach((name) => {
            const match = name.match(pattern);
            if (match) {
                indexes.add(Number(match[1]));
            }
        });

        return [...indexes].sort((a, b) => a - b);
    }

    resetDraftForm() {
        const form = this.getElement('#ticketForm');
        if (!form) return;

        const confirmed = confirm('Are you sure you want to reset this form?');
        if (!confirmed) return;

        this.removeDraft();
        form.reset();
        if (document.getElementById('refundAdjustment')) this.toggleRefundAdjustment(false);
        this.resetDynamicState();
        this.clearAllErrors();
        this.calculateAll();
        this.showNotification('Form reset successfully.', 'success');
    }

    resetDynamicState() {
        const departureContainer = this.getElement(this.selectors.elements.departureContainer);
        const returnContainer = this.getElement(this.selectors.elements.returnContainer);
        const noDepartureMessage = this.getElement(this.selectors.elements.noDepartureMessage);
        const noReturnMessage = this.getElement(this.selectors.elements.noReturnMessage);
        const returnSection = this.getElement("#returnJourneySection");
        const paymentWrapper = this.getElement(this.selectors.elements.paymentInfoWrapper);
        const coPassengerWrapper = this.getElement(this.selectors.elements.coPassengersWrapper);

        this.currentPackages = [];
        this.paymentIndex = 0;
        this.coPassengerIndex = 0;

        if (departureContainer) departureContainer.innerHTML = '';
        if (returnContainer) returnContainer.innerHTML = '';
        if (noDepartureMessage) noDepartureMessage.classList.remove('hidden');
        if (noReturnMessage) noReturnMessage.classList.remove('hidden');
        if (returnSection) returnSection.style.display = 'none';

        if (paymentWrapper) {
            this.removeDynamicRows(paymentWrapper, this.selectors.classes.paymentEntry);
            this.addPaymentEntry(paymentWrapper);
        }

        if (coPassengerWrapper) {
            this.removeDynamicRows(coPassengerWrapper, this.selectors.classes.coPassenger);
        }

        this.setValue('total_tickets', '0');
        this.setValue('ticket_value', '0');
        this.setValue('other_fee', '0');
        this.setValue('total_payable', '0.00');
        this.setValue('received_amount', '0.00');
        this.setValue('bftn_pending_amount', '0.00');
        this.setValue('due_amount', '0.00');
        this.updateCollectionAddress?.();
    }

    removeDynamicRows(wrapper, selector) {
        wrapper.querySelectorAll(selector).forEach((row) => row.remove());
    }

    getStoredDraft() {
        try {
            return localStorage.getItem(this.constants.DRAFT_KEY);
        } catch (error) {
            console.error('Unable to read ticket sale draft:', error);
            return null;
        }
    }

    storeDraft(draft) {
        try {
            localStorage.setItem(this.constants.DRAFT_KEY, JSON.stringify(draft));
        } catch (error) {
            console.error('Unable to save ticket sale draft:', error);
        }
    }

    removeDraft() {
        try {
            localStorage.removeItem(this.constants.DRAFT_KEY);
        } catch (error) {
            console.error('Unable to remove ticket sale draft:', error);
        }
    }

    setupShipAndJourneyListeners() {
        this.addEventListener('ship_id', 'change', () => this.loadTicketCategories());
        this.addEventListener('return_date', 'change', () => this.toggleReturnJourneySection());
    }

    setupMobileAndWhatsAppListeners() {
        const mobileField = this.getElement(this.selectors.elements.mobileField);
        const whatsappField = this.getElement(this.selectors.elements.whatsappField);
        const whatsappUsernameField = this.getElement(this.selectors.elements.whatsappUsernameField);

        [whatsappField, whatsappUsernameField].forEach((field) => {
            field?.addEventListener('input', () => {
                this.clearFieldError(whatsappField);
                this.clearFieldError(whatsappUsernameField);
            });
        });

        if (!mobileField) return;

        mobileField.addEventListener('input', () => {
            const checkbox = this.getElement(this.selectors.elements.sameAsMobileCheckbox);
            if (checkbox?.checked) this.handleSameAsMobileCheckbox();
        });

        this.addEventListener('sameAsMobileCheckbox', 'change', () => this.handleSameAsMobileCheckbox());
    }

    initializeComponents() {
        this.initializeCoPassenger();
        this.initializePaymentMethod();
    }

    //  DOM UTILITIES 
    addEventListener(elementId, event, callback) {
        const element = document.getElementById(elementId);
        if (element) {
            element.addEventListener(event, callback);
        } else {
            console.warn(`Element with ID '${elementId}' not found`);
        }
    }

    getElement(selector) {
        return document.querySelector(selector);
    }

    getElements(selector) {
        return document.querySelectorAll(selector);
    }

    getFormField(name) {
        const form = this.getElement('#ticketForm');
        if (!form) return null;

        return form.elements.namedItem(name);
    }

    getValue(elementId) {
        const element = document.getElementById(elementId);
        return element ? element.value.trim() : '';
    }

    setValue(elementId, value) {
        const element = document.getElementById(elementId);
        if (element) element.value = value;
    }

    //  MOBILE & WHATSAPP 
    handleSameAsMobileCheckbox() {
        const checkbox = this.getElement(this.selectors.elements.sameAsMobileCheckbox);
        const mobileField = this.getElement(this.selectors.elements.mobileField);
        const whatsappField = this.getElement(this.selectors.elements.whatsappField);

        if (checkbox.checked) {
            const mobileValue = mobileField.value.trim();

            if (!mobileValue) {
                this.showNotification("Please enter mobile number first", "warning");
                checkbox.checked = false;
                mobileField.focus();
                return;
            }

            if (!this.isValidMobile(mobileValue)) {
                this.showNotification("Please enter a valid mobile number first", "warning");
                checkbox.checked = false;
                mobileField.focus();
                return;
            }

            whatsappField.value = mobileValue;
            whatsappField.classList.add('bg-gray-100', 'dark:bg-gray-800', 'text-gray-500', 'dark:text-gray-400');
            this.clearFieldError(whatsappField);
        } else {
            whatsappField.disabled = false;
            whatsappField.classList.remove('bg-gray-100', 'dark:bg-gray-800', 'text-gray-500', 'dark:text-gray-400');
            whatsappField.value = '';
        }
    }

    // TICKET CATEGORIES 
    async loadTicketCategories() {
        const shipId = this.getValue("ship_id");
        const returnDate = this.getValue("return_date");
        const departureContainer = this.getElement(this.selectors.elements.departureContainer);
        const returnContainer = this.getElement(this.selectors.elements.returnContainer);
        const noDepartureMessage = this.getElement(this.selectors.elements.noDepartureMessage);
        const noReturnMessage = this.getElement(this.selectors.elements.noReturnMessage);

        if (!shipId) {
            departureContainer.innerHTML = '';
            returnContainer.innerHTML = '';
            noDepartureMessage.classList.remove("hidden");
            noReturnMessage.classList.remove("hidden");
            return;
        }

        this.showLoadingState(departureContainer, returnContainer);
        noDepartureMessage.classList.add("hidden");
        noReturnMessage.classList.add("hidden");

        try {
            const response = await fetch(`/ship-packages/${shipId}?length=100`);
            if (!response.ok) throw new Error(`Server error: ${response.status}`);

            const payload = await response.json();
            const packages = this.normalizePackageResponse(payload);
            this.currentPackages = packages;
            this.renderTicketCategories(packages, returnDate);

        } catch (error) {
            console.error("Error fetching packages:", error);
            this.showErrorState(departureContainer, returnContainer);
        }
    }

    normalizePackageResponse(payload) {
        if (Array.isArray(payload)) {
            return payload;
        }

        if (Array.isArray(payload?.data)) {
            return payload.data;
        }

        return [];
    }

    showLoadingState(departureContainer, returnContainer) {
        const loadingHTML = '<div class="text-gray-500 dark:text-gray-400">Loading categories...</div>';
        departureContainer.innerHTML = loadingHTML;
        returnContainer.innerHTML = loadingHTML;
    }

    showErrorState(departureContainer, returnContainer) {
        const errorHTML = '<div class="text-red-500 dark:text-red-400">Error loading ticket categories</div>';
        departureContainer.innerHTML = errorHTML;
        returnContainer.innerHTML = errorHTML;
    }

    renderTicketCategories(packages, returnDate) {
        const departureContainer = this.getElement(this.selectors.elements.departureContainer);
        const returnContainer = this.getElement(this.selectors.elements.returnContainer);
        const noDepartureMessage = this.getElement(this.selectors.elements.noDepartureMessage);
        const noReturnMessage = this.getElement(this.selectors.elements.noReturnMessage);

        departureContainer.innerHTML = '';
        returnContainer.innerHTML = '';

        if (packages?.length > 0) {
            packages.forEach((pkg, index) => {
                departureContainer.appendChild(this.createCategoryField(pkg, index, 'departure'));
            });

            if (returnDate) {
                packages.forEach((pkg, index) => {
                    returnContainer.appendChild(this.createCategoryField(pkg, index, 'return'));
                });
                noReturnMessage.classList.add("hidden");
            } else {
                noReturnMessage.classList.remove("hidden");
            }

            this.attachTicketQuantityListeners();
            this.calculateTotalTickets();
            this.calculateTicketValue();
            this.updateCoPassengerRows();
        } else {
            this.showNoCategoriesMessage(departureContainer, returnContainer);
        }
    }

    createCategoryField(pkg, index, type) {
        const div = document.createElement("div");
        div.classList.add("grid", "grid-cols-2", "gap-4", "items-end");

        const singlePrice = parseFloat(pkg.price) || 0;
        const roundTripPrice = parseFloat(pkg.round_trip_price) || 0;
        const returnTripPrice = roundTripPrice > 0 ? (roundTripPrice - singlePrice) : singlePrice;

        div.innerHTML = `
            <div>
                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">
                    ${this.escapeHtml(pkg.name || 'Unnamed Category')} (${type === 'departure' ? 'Departure' : 'Return'})
                </label>
                <input type="hidden" name="ticket_categories[${type}][${index}][name]" value="${this.escapeHtml(pkg.name || '')}">
                <input type="hidden" name="ticket_categories[${type}][${index}][package_id]" value="${pkg.id || ''}">
                <input type="hidden" class="ticket-price" data-package-id="${pkg.id}" data-type="${type}" value="${singlePrice}">
                <input type="hidden" class="ticket-round-trip-price" data-package-id="${pkg.id}" data-type="${type}" value="${roundTripPrice}">
                <input type="hidden" class="ticket-return-price" data-package-id="${pkg.id}" data-type="${type}" value="${returnTripPrice}">
                <p class="text-sm text-gray-600 dark:text-gray-400">
                    Category: ${this.escapeHtml(pkg.name || 'Unnamed')}<br>
                    ${type === 'departure' ? `Departure: ৳${singlePrice.toFixed(2)}` : `Return: ৳${returnTripPrice.toFixed(2)}`}
                    ${roundTripPrice > 0 ? `<br>Round trip: ৳${roundTripPrice.toFixed(2)}` : ''}
                </p>
            </div>
            <div>
                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">
                    Quantity
                </label>
                <input type="number" 
                    name="ticket_categories[${type}][${index}][quantity]" 
                    value="0" 
                    min="0" 
                    class="ticket-quantity w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white rounded-lg px-3 py-2 focus:ring-2 focus:ring-blue-500 transition"
                    data-package-id="${pkg.id}"
                    data-type="${type}">
            </div>
        `;
        return div;
    }

    attachTicketQuantityListeners() {
        // Elements are freshly rebuilt on every render, so attaching directly is
        // safe and avoids the previous dead removeEventListener call.
        this.getElements(this.selectors.classes.ticketQuantity).forEach(input => {
            input.addEventListener('input', () => this.handleTicketQuantityChange());
        });
    }

    handleTicketQuantityChange() {
        this.calculateTotalTickets();
        this.calculateTicketValue();
        this.updateCoPassengerRows();
    }

    //  CALCULATION METHODS 
    calculateTicketValue() {
        const hasReturnJourney = !!this.getValue("return_date");
        const totalTicketValue = hasReturnJourney ?
            this.calculateRoundTripPricing() :
            this.calculateSingleJourneyPricing();

        this.setValue("ticket_value", totalTicketValue.toFixed(2));
        this.calculateTotalPayable();
    }

    calculateSingleJourneyPricing() {
        let total = 0;
        this.getElements(this.selectors.classes.ticketQuantity).forEach(input => {
            const quantity = parseInt(input.value) || 0;
            const packageId = input.getAttribute('data-package-id');

            if (quantity > 0) {
                const pkg = this.currentPackages.find(p => p.id == packageId);
                if (pkg) {
                    total += quantity * (parseFloat(pkg.price) || 0);
                }
            }
        });
        return total;
    }

    calculateRoundTripPricing() {
        let total = 0;

        this.currentPackages.forEach(pkg => {
            const pkgId = pkg.id;
            const departureQty = this.getQuantity(pkgId, 'departure');
            const returnQty = this.getQuantity(pkgId, 'return');
            const singlePrice = parseFloat(pkg.price) || 0;
            const roundTripPrice = parseFloat(pkg.round_trip_price) || 0;
            const returnOnlyPrice = roundTripPrice > 0 ? roundTripPrice - singlePrice : singlePrice;

            const paired = Math.min(departureQty, returnQty);

            if (paired > 0 && roundTripPrice > 0) {
                total += paired * roundTripPrice;
            } else {
                total += paired * (singlePrice + returnOnlyPrice);
            }

            const remainingDeparture = departureQty - paired;
            const remainingReturn = returnQty - paired;

            total += remainingDeparture * singlePrice;
            total += remainingReturn * returnOnlyPrice;
        });

        return total;
    }

    getQuantity(packageId, type) {
        const input = this.getElement(
            `.ticket-quantity[data-package-id="${packageId}"][data-type="${type}"]`
        );
        return parseInt(input?.value) || 0;
    }

    calculateTotalTickets() {
        let total = 0;
        this.getElements(this.selectors.classes.ticketQuantity).forEach(input => {
            total += parseInt(input.value) || 0;
        });
        this.setValue("total_tickets", total);
    }

    calculateTotalDepartureTickets() {
        let totalDeparture = 0;
        this.getElements('.ticket-quantity[data-type="departure"]').forEach(input => {
            totalDeparture += parseInt(input.value) || 0;
        });
        return totalDeparture;
    }

    calculateAll() {
        this.calculateTotalPayable();
        this.calculateDue();
    }

    calculateTotalPayable() {
        const TicketValue = parseFloat(this.getValue("ticket_value")) || 0;
        const otherChargesFee = parseFloat(this.getValue("other_fee")) || 0;
        const discountAmount = parseFloat(this.getValue("discount_amount")) || 0;
        const totalPayable = Math.max(0, TicketValue + otherChargesFee - discountAmount);
        this.setValue("total_payable", totalPayable.toFixed(2));
        this.calculateDue();
    }

    calculateDue() {
        const totalPayable = parseFloat(this.getValue("total_payable")) || 0;
        const receivedAmount = parseFloat(this.getValue("received_amount")) || 0;
        const pendingBftnAmount = parseFloat(this.getValue("bftn_pending_amount")) || 0;
        const dueAmount = Math.max(0, totalPayable - receivedAmount - pendingBftnAmount);
        const extraReceivedAmount = Math.max(0, receivedAmount - totalPayable);

        this.setValue("due_amount", dueAmount.toFixed(2));
        this.setValue("extra_received_amount", extraReceivedAmount.toFixed(2));
    }

    //  FORM VALIDATION 
    async handleReviewClick() {
        this.clearAllErrors();

        const validationSteps = [
            () => this.validateRequiredFields(),
            () => this.validateMobileNumbers(),
            () => this.validateAmounts(),
            () => this.validatePaymentMethods(),
            () => this.validateCoPassengers()
        ];

        for (let step of validationSteps) {
            const result = step();
            if (!result.isValid) {
                if (result.firstErrorField) {
                    result.firstErrorField.focus();
                    result.firstErrorField.scrollIntoView({
                        behavior: 'smooth',
                        block: 'center'
                    });
                }
                return;
            }
        }

        try {
            const isDuplicate = await this.checkDuplicateTicket();
            if (isDuplicate.exists) {
                this.showDuplicateWarning();
            } else {
                this.showReviewModal();
            }
        } catch (error) {
            console.error('Error checking duplicate:', error);
            this.showNotification('Something went wrong while checking duplicates.', 'error');
        }
    }

    validateRequiredFields() {
        let isValid = true;
        let firstErrorField = null;

        const collectFromOffice = Boolean(this.getElement('#collect_from_office')?.checked || this.getElement('#collect_from_coxsbazar')?.checked);

        this.constants.REQUIRED_FIELDS.forEach(({ name, label }) => {
            const field = this.getElement(`[name="${name}"]`)
                || this.getElement(`#${CSS.escape(name)}`);
            const value = field?.value?.toString().trim() || '';

            if (!value) {
                this.showFieldError(field, `${label} is required`);
                isValid = false;
                if (!firstErrorField) firstErrorField = field;
            }
        });

        if (!collectFromOffice) {
            const address = this.getElement('#address');
            if (!address?.value?.trim()) {
                this.showFieldError(address, 'Address is required');
                isValid = false;
                firstErrorField ??= address;
            }
        }

        const whatsappField = this.getElement(this.selectors.elements.whatsappField);
        const whatsappUsernameField = this.getElement(this.selectors.elements.whatsappUsernameField);
        const hasWhatsappNumber = Boolean(whatsappField?.value.trim());
        const hasWhatsappUsername = Boolean(whatsappUsernameField?.value.trim());

        if (!hasWhatsappNumber && !hasWhatsappUsername) {
            this.showFieldError(whatsappField, 'Enter a WhatsApp number or username.');
            isValid = false;
            firstErrorField ??= whatsappField;
        } else {
            this.clearFieldError(whatsappField);
            this.clearFieldError(whatsappUsernameField);
        }

        return { isValid, firstErrorField };
    }

    validateMobileNumbers() {
        let isValid = true;
        let firstErrorField = null;

        const mobileField = this.getElement(this.selectors.elements.mobileField);
        const mobileValue = mobileField.value.trim();

        if (mobileValue && !this.isValidMobile(mobileValue)) {
            this.showFieldError(mobileField, "Enter valid mobile number (01XXXXXXXXX)");
            isValid = false;
            firstErrorField = mobileField;
        }

        const whatsappField = this.getElement(this.selectors.elements.whatsappField);
        const whatsappValue = whatsappField.value.trim();
        const isWhatsAppDisabled = whatsappField.disabled;

        if (!isWhatsAppDisabled && whatsappValue && !this.isValidMobile(whatsappValue)) {
            this.showFieldError(whatsappField, "Enter valid WhatsApp number (01XXXXXXXXX)");
            isValid = false;
            if (!firstErrorField) firstErrorField = whatsappField;
        }

        return { isValid, firstErrorField };
    }

    validateAmounts() {
        let isValid = true;
        let firstErrorField = null;

        const TicketValue = parseFloat(this.getValue("ticket_value")) || 0;
        const receivedAmount = parseFloat(this.getValue("received_amount")) || 0;
        const hasPendingBftnPayment = Array.from(
            this.getElements(this.selectors.classes.paymentEntry)
        ).some((entry) => {
                const isBftn = entry.querySelector('.payment-is-bftn')?.checked;
                const amount = parseFloat(entry.querySelector(this.selectors.classes.paymentAmountInput)?.value) || 0;

                return isBftn && amount > 0;
            });

        if (TicketValue <= 0) {
            this.showFieldError(this.getElement(this.selectors.elements.TicketValue), "Ticket price must be greater than 0");
            isValid = false;
            firstErrorField = this.getElement(this.selectors.elements.TicketValue);
        }

        if (receivedAmount <= 0 && !hasPendingBftnPayment) {
            this.showFieldError(this.getElement(this.selectors.elements.receivedAmount), "Received amount must be greater than 0");
            isValid = false;
            if (!firstErrorField) firstErrorField = this.getElement(this.selectors.elements.receivedAmount);
        }

        return { isValid, firstErrorField };
    }

    validatePaymentMethods() {
        const paymentEntries = this.getElements(this.selectors.classes.paymentEntry);
        let hasValidPayment = this.refundAdjustmentAmount() > 0;

        const refundAmount = document.getElementById('refund_adjustment_amount');
        if (document.getElementById('adjustFromRefund')?.checked &&
            (!this.refundAdjustmentAmount() || !refundAmount.reportValidity() || this.refundAdjustmentAmount() > Number(this.getValue('total_payable')))) {
            this.showTopError('Select an approved refund and enter an amount within the available balance and sale payable.');
            return { isValid: false, firstErrorField: refundAmount };
        }

        paymentEntries.forEach(entry => {
            const method = entry.querySelector(this.selectors.classes.paymentMethodSelect).value;
            const amount = parseFloat(entry.querySelector(this.selectors.classes.paymentAmountInput).value) || 0;

            if (method && amount > 0) {
                hasValidPayment = true;
            }
        });

        if (!hasValidPayment) {
            this.showTopError("Please add at least one valid payment method with amount");
            return { isValid: false, firstErrorField: null };
        }

        return { isValid: true, firstErrorField: null };
    }

    validateCoPassengers() {
        const wrapper = this.getElement(this.selectors.elements.coPassengersWrapper);
        const coPassengerRows = wrapper.querySelectorAll(this.selectors.classes.coPassenger);
        let isValid = true;
        let firstErrorField = null;

        coPassengerRows.forEach((row, index) => {
            const nameField = row.querySelector('input[name$="[name]"]');
            const nameValue = nameField?.value?.toString().trim() || '';

            if (!nameValue) {
                this.showFieldError(nameField, `Co-passenger name is required`);
                isValid = false;
                if (!firstErrorField) firstErrorField = nameField;
            }
        });

        return { isValid, firstErrorField };
    }

    //  CO-PASSENGER MANAGEMENT 
    initializeCoPassenger() {
        const wrapper = this.getElement(this.selectors.elements.coPassengersWrapper);
        const addBtn = this.getElement(this.selectors.elements.addCoPassengerBtn);

        wrapper.addEventListener("click", (e) => {
            if (e.target.closest(this.selectors.classes.removeCoPassengerBtn)) {
                const coPassengerRow = e.target.closest(this.selectors.classes.coPassenger);
                if (coPassengerRow) {
                    coPassengerRow.remove();
                    this.updateCoPassengerIndex();
                    this.saveDraftSoon();
                }
            }
        });

        addBtn.addEventListener("click", () => {
            this.addCoPassengerField(wrapper);
            this.saveDraftSoon();
        });
        // this.addCoPassengerField(wrapper);
    }

    updateCoPassengerRows() {
        const totalDepartureTickets = this.calculateTotalDepartureTickets();
        const requiredRows = Math.max(0, totalDepartureTickets - 1); // main passenger is in the main form: co-passengers = departure tickets - 1, min 0 
        const wrapper = this.getElement(this.selectors.elements.coPassengersWrapper);
        const currentRows = wrapper.querySelectorAll(this.selectors.classes.coPassenger).length;

        if (requiredRows > currentRows) {
            const rowsToAdd = requiredRows - currentRows;
            for (let i = 0; i < rowsToAdd; i++) {
                this.addCoPassengerField(wrapper);
            }
        } else if (requiredRows < currentRows) {
            const rowsToRemove = currentRows - requiredRows;
            const rows = wrapper.querySelectorAll(this.selectors.classes.coPassenger);

            for (let i = 0; i < rowsToRemove && rows.length > 0; i++) {
                rows[rows.length - 1 - i].remove();
            }
        }

        this.updateCoPassengerIndex();
        this.updateCoPassengerInfoMessage(totalDepartureTickets);
    }

    updateCoPassengerInfoMessage(totalDepartureTickets) {
        const infoDiv = this.getElement(this.selectors.elements.coPassengerInfo);
        if (!infoDiv) return;

        if (totalDepartureTickets > 1) {
            infoDiv.innerHTML = `
                <div class="bg-blue-50 border border-blue-200 text-blue-800 px-4 py-3 rounded-lg dark:bg-blue-900/20 dark:border-blue-800 dark:text-blue-200">
                    <p class="text-sm font-medium">
                        <i class="fas fa-info-circle mr-2"></i>
                        ${totalDepartureTickets} departure ticket(s) require ${Math.max(0, totalDepartureTickets - 1)} co-passenger row(s). The main passenger is entered in the main form.
                    </p>
                </div>
            `;
            infoDiv.classList.remove('hidden');
        } else {
            infoDiv.innerHTML = `
                <div class="bg-yellow-50 border border-yellow-200 text-yellow-800 px-4 py-3 rounded-lg dark:bg-yellow-900/20 dark:border-yellow-800 dark:text-yellow-200">
                    <p class="text-sm font-medium">
                        <i class="fas fa-exclamation-triangle mr-2"></i>
                        One or fewer departure tickets - no co-passengers required (main passenger is in the main form).
                    </p>
                </div>
            `;
            infoDiv.classList.remove('hidden');
        }
    }

    updateCoPassengerIndex() {
        const wrapper = this.getElement(this.selectors.elements.coPassengersWrapper);
        const rows = wrapper.querySelectorAll(this.selectors.classes.coPassenger);

        rows.forEach((row, index) => {
            const nameInput = row.querySelector('input[name$="[name]"]');
            if (nameInput) nameInput.name = `co_passengers[${index}][name]`;

            const nidInput = row.querySelector('input[name$="[nid]"]');
            if (nidInput) nidInput.name = `co_passengers[${index}][nid]`;

            const mobileInput = row.querySelector('input[name$="[co_passernger_number]"]');
            if (mobileInput) mobileInput.name = `co_passengers[${index}][co_passernger_number]`;

            const dateOfBirthInput = row.querySelector('input[name$="[date_of_birth]"]');
            if (dateOfBirthInput) dateOfBirthInput.name = `co_passengers[${index}][date_of_birth]`;

            const removeBtn = row.querySelector(this.selectors.classes.removeCoPassengerBtn);
            if (removeBtn) {
                removeBtn.disabled = rows.length === 0;
                removeBtn.classList.toggle('opacity-50', rows.length === 0);
                removeBtn.classList.toggle('cursor-not-allowed', rows.length === 0);
            }
        });

        this.coPassengerIndex = rows.length;
    }

    addCoPassengerField(wrapper) {
        const div = document.createElement("div");
        div.classList.add("co-passenger", "grid", "grid-cols-3", "gap-4", "p-4", "border", "border-gray-200", "dark:border-gray-700", "rounded-lg");

        div.innerHTML = `
            <div>
                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">
                    Co-Passenger Name
                </label>
                <input type="text" name="co_passengers[${this.coPassengerIndex}][name]" placeholder="Enter co-passenger name"
                    class="w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white rounded-lg px-3 py-2 focus:ring-2 focus:ring-blue-500 transition">
            </div>

            <div class="flex items-end gap-2">
                <div class="flex-1">
                    <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">
                        Co-Passenger NID
                    </label>
                    <input type="text" name="co_passengers[${this.coPassengerIndex}][nid]" placeholder="Enter NID"
                        class="w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white rounded-lg px-3 py-2 focus:ring-2 focus:ring-blue-500 transition">
                </div>
            </div>

            

            <div class="flex items-end gap-2">
                <div class="flex-1">
                    <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">
                        Co-Passenger Mobile Number
                    </label>
                    <input type="number" name="co_passengers[${this.coPassengerIndex}][co_passernger_number]" placeholder="Enter Mobile Number"
                        class="w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white rounded-lg px-3 py-2 focus:ring-2 focus:ring-blue-500 transition">
                </div>
                <button type="button" class="removeCoPassengerBtn fa-solid fa-trash px-3 py-2 text-red-600 hover:text-red-800 font-semibold transition"></button>
            </div>

            

            <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">
                                Date Of Birth
                            </label>
                            <input type="date" name="co_passengers[${this.coPassengerIndex}][date_of_birth]" 
                                class="w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white rounded-lg px-4 py-3 focus:ring-2 focus:ring-blue-500 focus:border-transparent transition shadow-sm">
                        </div>

             
        `;

        wrapper.insertBefore(div, this.getElement(this.selectors.elements.addCoPassengerBtn));
        this.coPassengerIndex++;
    }

    // PAYMENT MANAGEMENT 
    initializePaymentMethod() {
        const wrapper = this.getElement(this.selectors.elements.paymentInfoWrapper);
        const addBtn = this.getElement(this.selectors.elements.addPaymentInfo);

        addBtn.addEventListener("click", () => {
            this.addPaymentEntry(wrapper);
            this.saveDraftSoon();
        });
        this.addPaymentEntry(wrapper);
    }

    addPaymentEntry(wrapper) {
        const div = document.createElement("div");
        div.classList.add("payment-entry", "grid", "grid-cols-7", "gap-4", "p-4", "border", "border-gray-200", "dark:border-gray-700", "rounded-lg", "bg-white", "dark:bg-gray-800");

        div.innerHTML = `
            <div class="col-span-2">
                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">
                    Payment Method <span class="text-red-500">*</span>
                </label>
                <select name="payment_methods[${this.paymentIndex}][method]" 
                    class="payment-method-select w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white rounded-lg px-3 py-2 focus:ring-2 focus:ring-blue-500 transition">
                    <option value="">Select method</option>
                    <option value="Cash">Cash</option>
                    <option value="Bkash">Bkash</option>
                    <option value="Nagad">Nagad</option>
                    <option value="Bank Transfer">Bank Transfer</option>
                </select>
                <label class="mt-2 flex items-center gap-2 text-xs text-gray-700">
                    <input type="checkbox" name="payment_methods[${this.paymentIndex}][is_bftn]" value="1" class="payment-is-bftn" disabled>
                    This payment is BFTN
                </label>
                <div class="payment-bftn-date-wrapper mt-2 hidden">
                    <label class="mb-1 block text-xs text-gray-600">Tentative deposit date</label>
                    <input type="datetime-local" name="payment_methods[${this.paymentIndex}][bftn_issue_datetime]"
                        class="w-full border border-gray-300 rounded-lg px-3 py-2">
                </div>
            </div>

            <div class="col-span-2">
                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">
                   Receive Amount (৳) <span class="text-red-500">*</span>
                </label>
                <input type="number" name="payment_methods[${this.paymentIndex}][amount]" 
                    placeholder="Enter amount"
                    class="payment-amount-input w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white rounded-lg px-3 py-2 focus:ring-2 focus:ring-blue-500 transition"
                    step="0.01" min="0" value="0">
            </div>

            <div class="col-span-2">
                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">
                   Date <span class="text-red-500">*</span>
                </label>
                <input type="date"
                    name="payment_methods[${this.paymentIndex}][paid_date]"
                    class="w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white rounded-lg px-3 py-2 focus:ring-2 focus:ring-blue-500 transition"
                    value="${new Date().toISOString().slice(0, 10)}">
            </div>

            <div class="col-span-2">
                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">
                   Transection Id <span class="text-red-500">*</span>
                </label>
                <input type="text" name="payment_methods[${this.paymentIndex}][transaction_id]" 
                    placeholder="Enter transaction ID"
                    class="payment-transaction-id-input w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white rounded-lg px-3 py-2 focus:ring-2 focus:ring-blue-500 transition"
                   >
            </div>

            <div class="col-span-2">
  <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">
    Date & Time
  </label>

  <input
  type="datetime-local"
  name="payment_methods[${this.paymentIndex}][payment_datetime]"
  value="${(() => {
                const d = new Date();
                d.setMinutes(d.getMinutes() - d.getTimezoneOffset());
                return d.toISOString().slice(0, 16);
            })()}"
  class="w-full border border-gray-300 dark:border-gray-600 bg-gray-100 dark:bg-gray-700 dark:text-white rounded-lg px-4 py-3 shadow-sm"
>

</div>



            <div class="col-span-3">
                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">
                    Payment Proof (screenshot)
                    <span class="text-xs text-gray-500">(transaction ID না থাকলে আপলোড করুন)</span>
                </label>
                <input type="file" name="payment_methods[${this.paymentIndex}][proof_file]"
                    accept="image/*,application/pdf"
                    class="payment-proof-input w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white rounded-lg px-3 py-2 focus:ring-2 focus:ring-blue-500 transition">
                <div class="payment-proof-preview mt-2 text-xs text-gray-500 dark:text-gray-400"></div>
            </div>

            <div class="col-span-6">
                <label class="block text-sm font-medium text-gray-700 dark:text-gray-300 mb-2">
                    Remarks (optional)
                </label>
                <textarea
                    name="payment_methods[${this.paymentIndex}][remark]"
                    placeholder="Enter remarks"
                    rows="3"
                    class="w-full border border-gray-300 dark:border-gray-600 dark:bg-gray-700 dark:text-white rounded-lg px-3 py-2 focus:ring-2 focus:ring-blue-500 transition"
                ></textarea>
            </div>

            <div class="flex items-end col-span-1">
                <button type="button"
                    class="removePaymentBtn fa-solid fa-trash w-full px-3 py-2 text-red-600 hover:text-red-800 font-semibold transition hover:bg-red-100 dark:bg-red-900/20 dark:hover:bg-red-900/30 rounded-lg">
                </button>
            </div>
        `;

        wrapper.insertBefore(div, this.getElement(this.selectors.elements.addPaymentInfo));
        this.attachPaymentEventListeners(div);
        this.paymentIndex++;
    }

    attachPaymentEventListeners(div) {
        const amountInput = div.querySelector(this.selectors.classes.paymentAmountInput);
        const methodSelect = div.querySelector(this.selectors.classes.paymentMethodSelect);
        const removeBtn = div.querySelector(this.selectors.classes.removePaymentBtn);
        const proofInput = div.querySelector('.payment-proof-input');
        const bftnCheckbox = div.querySelector('.payment-is-bftn');
        const bftnDateWrapper = div.querySelector('.payment-bftn-date-wrapper');

        const updateBftnAvailability = () => {
            const isBankTransfer = methodSelect.value === 'Bank Transfer';
            bftnCheckbox.disabled = !isBankTransfer;

            if (!isBankTransfer) {
                bftnCheckbox.checked = false;
            }

            bftnDateWrapper.classList.toggle('hidden', !isBankTransfer || !bftnCheckbox.checked);
            this.calculatePaymentTotals();
        };

        amountInput.addEventListener('input', () => {
            this.calculatePaymentTotals();
            this.calculateTotalPayable();
            this.saveDraftSoon();
        });

        methodSelect.addEventListener('change', () => {
            updateBftnAvailability();
            this.calculateTotalPayable();
            this.saveDraftSoon();
        });

        bftnCheckbox.addEventListener('change', () => {
            updateBftnAvailability();
            this.saveDraftSoon();
        });

        removeBtn.addEventListener('click', () => {
            div.remove();
            this.updatePaymentMethodIndexes();
            this.calculatePaymentTotals();
            this.calculateTotalPayable();
            this.saveDraftSoon();
        });

        proofInput?.addEventListener('change', () => this.previewPaymentProof(proofInput));

        div.addEventListener('input', () => this.saveDraftSoon());
        div.addEventListener('change', () => this.saveDraftSoon());
        updateBftnAvailability();
    }

    previewPaymentProof(input) {
        const preview = input.closest('div')?.querySelector('.payment-proof-preview');
        if (!preview) return;

        preview.textContent = '';

        const file = input.files?.[0];
        if (!file) return;

        if (file.type.startsWith('image/')) {
            const image = document.createElement('img');
            image.src = URL.createObjectURL(file);
            image.alt = 'Payment proof preview';
            image.className = 'mt-1 h-20 w-20 object-cover rounded border border-gray-200 dark:border-gray-600';
            preview.appendChild(image);
        }

        const caption = document.createElement('span');
        caption.className = 'block mt-1';
        caption.textContent = `${file.name} (${(file.size / 1024).toFixed(0)} KB)`;
        preview.appendChild(caption);
    }

    updatePaymentMethodIndexes() {
        const rows = this.getElements(this.selectors.classes.paymentEntry);

        rows.forEach((row, index) => {
            row.querySelectorAll('[name^="payment_methods["]').forEach((field) => {
                field.name = field.name.replace(/^payment_methods\[\d+\]/, `payment_methods[${index}]`);
            });
        });

        this.paymentIndex = rows.length;
    }

    calculatePaymentTotals() {
        let totalReceived = this.refundAdjustmentAmount();
        let pendingBftnAmount = 0;

        this.getElements(this.selectors.classes.paymentEntry).forEach(entry => {
            const amount = parseFloat(entry.querySelector(this.selectors.classes.paymentAmountInput)?.value) || 0;
            const isPendingBftn = entry.querySelector('.payment-is-bftn')?.checked;

            if (isPendingBftn) {
                pendingBftnAmount += amount;
            } else {
                totalReceived += amount;
            }
        });
        this.setValue("received_amount", totalReceived.toFixed(2));
        this.setValue("bftn_pending_amount", pendingBftnAmount.toFixed(2));
        this.calculateDue();
    }

    // REVIEW MODAL 
    showReviewModal() {
        this.fillReviewContent();

        const modal = this.getElement(this.selectors.elements.reviewModal);
        modal.classList.remove("hidden");
        modal.classList.add("flex");

        // Attach close handlers only once to avoid stacking listeners on repeated opens.
        if (modal.dataset.initialized === undefined) {
            modal.dataset.initialized = '1';

            modal.addEventListener("click", (e) => {
                if (e.target === modal || e.target.id === "modalBackdrop") this.closeModal();
            });

            this.getElement('#editInfoButton').addEventListener("click", () => this.closeModal());
            this.getElements('[data-modal-hide="reviewModal"]').forEach((btn) => {
                btn.addEventListener("click", () => this.closeModal());
            });
        }
    }

    closeModal() {
        const modal = this.getElement(this.selectors.elements.reviewModal);
        modal.classList.add("hidden");
        modal.classList.remove("flex");
    }

    fillReviewContent() {
        this.calculateTotalTickets();
        this.calculateDue();
        const formData = new FormData(this.getElement("#ticketForm"));
        formData.set("due_amount", this.getValue("due_amount"));
        formData.set("ticket_count", this.getValue("total_tickets"));
        let html = this.generateReviewContent(formData);
        this.getElement(this.selectors.elements.reviewContent).innerHTML = html;
    }

    generateReviewContent(formData) {
        let html = '<div class="grid grid-cols-3 gap-4">';
        html += this.generateBasicInfo(formData);
        html += '</div>';
        html += this.generatePaymentMethods();
        if (this.refundAdjustmentAmount() > 0) {
            html += `<div class="rounded-lg bg-blue-50 p-3 text-blue-900">Refund Adjusted: ${this.refundAdjustmentAmount().toFixed(2)} from refund #${Number(document.getElementById('refund_id').value)}</div>`;
        }
        html += this.generateTicketCategories();
        html += this.generateCoPassengerInfo();
        return html;
    }

    generateBasicInfo(formData) {
        let content = '';
        for (const [field, label] of Object.entries(this.constants.FIELD_LABELS)) {
            let value = this.formatReviewValue(field, formData.get(field));
            const isJourneyDate = ["journey_date", "return_date"].includes(field);
            const containerClasses = isJourneyDate
                ? 'rounded-lg bg-blue-600 p-3'
                : 'border-b border-gray-100 dark:border-gray-700 pb-2';
            const labelClasses = isJourneyDate ? 'text-white' : 'text-gray-500 dark:text-gray-400';
            const valueClasses = isJourneyDate ? 'text-white' : 'text-gray-900 dark:text-white';
            content += `
                <div class="${containerClasses}">
                    <dt class="text-sm font-medium ${labelClasses}">${label}</dt>
                    <dd class="mt-1 text-sm ${valueClasses} font-medium">${value}</dd>
                </div>`;
        }
        const office = this.getElement('#collect_from_coxsbazar')?.checked
            ? 'Collect from Cox’s Bazar office'
            : this.getElement('#collect_from_office')?.checked ? 'Collect from office'
                : this.getElement('#delivery_by_sundarban')?.checked ? 'Delivery by Sundarban' : 'Delivery by Steadfast';
        content += `<div><dt class="text-sm text-gray-500 dark:text-gray-400">Collection method</dt><dd class="text-sm dark:text-white">${office}</dd></div>`;
        return content;
    }

    formatReviewValue(field, value) {
        if (!value) return "Not specified";

        if (["ship_id", "company_id", "sales_source_id"].includes(field)) {
            const select = this.getElement(`select[name="${field}"]`);
            return this.escapeHtml(select?.options[select.selectedIndex]?.text.trim() || "Not specified");
        }

        if (field === "sold_by") {
            const sellerName = this.getElement('[name="sold_by"]')?.dataset.sellerName;

            return this.escapeHtml(sellerName || value);
        }

        if (["ticket_value", "other_fee", "discount_amount", "total_payable", "received_amount", "bftn_pending_amount", "due_amount"].includes(field)) {
            const formattedAmount = "৳ " + (parseFloat(value) || 0).toFixed(2);

            if (field === "discount_amount" || field === "due_amount") {
                return `<span class="text-red-600 dark:text-red-400 font-semibold">${formattedAmount}</span>`;
            }

            return formattedAmount;
        }

        if (["journey_date", "issued_date", "return_date", "date_of_birth"].includes(field)) {
            const date = new Date(value);
            if (!isNaN(date)) {
                return date.toLocaleDateString("en-US", {
                    year: "numeric",
                    month: "long",
                    day: "numeric",
                });
            }
        }

        return this.escapeHtml(value);
    }

    generatePaymentMethods() {
        const paymentMethods = [];
        this.getElements(this.selectors.classes.paymentEntry).forEach(entry => {
            const method = entry.querySelector(this.selectors.classes.paymentMethodSelect).value;
            const amount = parseFloat(entry.querySelector(this.selectors.classes.paymentAmountInput).value) || 0;
            if (method && amount > 0) paymentMethods.push({ method, amount });
        });

        if (paymentMethods.length === 0) return '';

        let html = `
            <div class="mt-6">
                <h4 class="text-lg font-semibold text-gray-800 dark:text-white mb-3 border-b pb-2">
                    Payment Methods
                </h4>
                <div class="space-y-3">
        `;

        paymentMethods.forEach(payment => {
            html += `
                <div class="flex justify-between items-center py-2 border-b border-gray-100 dark:border-gray-700">
                    <p class="text-sm font-medium text-gray-900 dark:text-white">${payment.method}</p>
                    <p class="text-sm font-medium text-gray-900 dark:text-white">৳ ${payment.amount.toFixed(2)}</p>
                </div>`;
        });

        html += `</div></div>`;
        return html;
    }

    generateTicketCategories() {
        const departureTickets = this.getTicketCategories('departure');
        const returnTickets = this.getTicketCategories('return');

        if (departureTickets.length === 0 && returnTickets.length === 0) return '';

        let html = `
            <div class="mt-6">
                <h4 class="text-lg font-semibold text-gray-800 dark:text-white mb-3 border-b pb-2">
                    Ticket Categories
                </h4>
                <div class="space-y-3">
        `;

        [...departureTickets, ...returnTickets].forEach(category => {
            html += `
                <div class="flex justify-between items-center py-2 border-b border-gray-100 dark:border-gray-700">
                    <div>
                        <p class="text-sm font-medium text-gray-900 dark:text-white">${category.name}</p>
                        <p class="text-sm text-gray-600 dark:text-gray-400">Type: ${category.type}</p>
                    </div>
                    <p class="text-sm font-medium text-gray-900 dark:text-white">Quantity: ${category.quantity}</p>
                </div>`;
        });

        html += `</div></div>`;
        return html;
    }

    getTicketCategories(type) {
        const categories = [];
        this.getElements(`.ticket-quantity[data-type="${type}"]`).forEach(input => {
            const quantity = parseInt(input.value) || 0;
            if (quantity > 0) {
                const name = input.closest('div').previousElementSibling.querySelector('input[name$="[name]"]').value;
                categories.push({ name, quantity, type: type === 'departure' ? 'Departure' : 'Return' });
            }
        });
        return categories;
    }

    generateCoPassengerInfo() {
        const coPassengerFields = [...this.getElements(this.selectors.classes.coPassenger)];
        if (coPassengerFields.length === 0) return '';

        let html = `
            <div class="mt-6">
                <h4 class="text-lg font-semibold text-gray-800 dark:text-white mb-3 border-b pb-2">
                    Co-Passenger Details
                </h4>
                <div class="space-y-3">
        `;

        coPassengerFields.forEach((group, index) => {
            const name = group.querySelector('input[name^="co_passengers"][name$="[name]"]')?.value?.trim() || "Not specified";
            const nid = group.querySelector('input[name^="co_passengers"][name$="[nid]"]')?.value?.trim() || "Not specified";
            const number = group.querySelector('input[name^="co_passengers"][name$="[co_passernger_number]"]')?.value?.trim() || "Not specified";
            const dob = group.querySelector('input[name^="co_passengers"][name$="[date_of_birth]"]')?.value?.trim() || "Not specified";
            html += `
                <div class="border-b flex item-center gap-5 border-gray-100 dark:border-gray-700 pb-2">
                    <p class="text-sm font-medium text-gray-900 dark:text-white">#${index + 1}. ${this.escapeHtml(name)}</p>
                    <p class="text-sm text-gray-600 dark:text-gray-400">NID: ${this.escapeHtml(nid)}</p>
                    <p class="text-sm text-gray-600 dark:text-gray-400">Number: ${this.escapeHtml(number)}</p>
                    <p class="text-sm text-gray-600 dark:text-gray-400">DOB: ${this.escapeHtml(dob)}</p>
                </div>`;
        });

        html += `</div></div>`;
        return html;
    }

    //  UTILITY METHODS 
    toggleReturnJourneySection() {
        const returnDate = this.getValue("return_date");
        const returnSection = this.getElement("#returnJourneySection");
        const noReturnMessage = this.getElement("#noReturnCategoriesMessage");

        if (returnDate) {
            returnSection.style.display = 'block';
            noReturnMessage.classList.add("hidden");
            this.loadTicketCategories();
        } else {
            returnSection.style.display = 'none';
            this.getElement("#returnTicketCategoriesContainer").innerHTML = '';
            noReturnMessage.classList.remove("hidden");
            this.calculateTotalTickets();
            this.calculateTicketValue();
            this.updateCoPassengerRows();
        }
    }

    showNoCategoriesMessage(departureContainer, returnContainer) {
        const messageHTML = '<div class="text-gray-500 dark:text-gray-400">No ticket categories available for this ship.</div>';
        departureContainer.innerHTML = messageHTML;
        returnContainer.innerHTML = messageHTML;
    }

    async checkDuplicateTicket() {
        const customerMobile = this.getElement('[name="customer_mobile"]').value.trim();
        const journeyDate = this.getElement('[name="journey_date"]').value;

        const response = await fetch("/ship-ticket-sales/check-duplicate", {
            method: "POST",
            headers: {
                "Content-Type": "application/json",
                "X-CSRF-TOKEN": this.getElement('meta[name="csrf-token"]').getAttribute("content"),
            },
            body: JSON.stringify({ customer_mobile: customerMobile, journey_date: journeyDate }),
        });

        if (!response.ok) throw new Error('Network response was not ok');
        return await response.json();
    }

    showDuplicateWarning() {
        Swal.fire({
            title: 'Duplicate Ticket Found',
            text: "This ticket was bought within 24 hours. Do you want to continue?",
            icon: "warning",
            showCancelButton: true,
            confirmButtonText: "Yes, continue",
            cancelButtonText: "Cancel",
            buttonsStyling: false,
            customClass: {
                confirmButton: "bg-blue-600 text-white",
                cancelButton: "bg-red-500 text-white",
            },
        }).then((result) => {
            if (result.isConfirmed) {
                this.showReviewModal();
            }
        });
    }

    isValidMobile(mobile) {
        return this.constants.MOBILE_REGEX.test(mobile);
    }

    escapeHtml(unsafe) {
        return unsafe
            .replace(/&/g, "&amp;")
            .replace(/</g, "&lt;")
            .replace(/>/g, "&gt;")
            .replace(/"/g, "&quot;")
            .replace(/'/g, "&#039;");
    }

    //  ERROR HANDLING 
    showFieldError(field, message) {
        if (!field) {
            return;
        }

        this.clearFieldError(field);

        field.classList.add("border-red-500", "dark:border-red-500", "focus:ring-red-500", "focus:border-red-500");
        field.classList.remove("border-gray-300", "dark:border-gray-600", "focus:ring-blue-500", "focus:border-blue-500");

        const errorDiv = document.createElement("div");
        errorDiv.className = "text-red-600 dark:text-red-400 text-sm mt-1 flex items-start animate-fadeIn";
        errorDiv.innerHTML = `
            <svg class="w-4 h-4 mr-1 mt-0.5 flex-shrink-0" fill="currentColor" viewBox="0 0 20 20">
                <path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7-4a1 1 0 11-2 0 1 1 0 012 0zM9 9a1 1 0 000 2v3a1 1 0 001 1h1a1 1 0 100-2v-3a1 1 0 00-1-1H9z" clip-rule="evenodd"/>
            </svg>
            ${message}
        `;

        const parent = field.parentNode;
        parent.appendChild(errorDiv);
        field._errorElement = errorDiv;
    }

    clearFieldError(field) {
        if (!field) {
            return;
        }

        field.classList.remove("border-red-500", "dark:border-red-500", "focus:ring-red-500", "focus:border-red-500");
        field.classList.add("border-gray-300", "dark:border-gray-600", "focus:ring-blue-500", "focus:border-blue-500");

        if (field._errorElement) {
            field._errorElement.remove();
            field._errorElement = null;
        }
    }

    clearAllErrors() {
        const topError = document.getElementById("topValidationError");
        if (topError) topError.remove();
        this.getElements("input, select").forEach(field => this.clearFieldError(field));
    }

    showTopError(message) {
        this.clearAllErrors();

        const errorDiv = document.createElement("div");
        errorDiv.id = "topValidationError";
        errorDiv.className = `
            fixed top-4 left-1/2 transform -translate-x-1/2
            bg-red-50 border border-red-200 text-red-800 px-6 py-4 
            rounded-lg shadow-lg flex items-center z-50 animate-fadeIn
            dark:bg-red-900/20 dark:border-red-800 dark:text-red-200
        `;
        errorDiv.innerHTML = `
            <svg class="w-5 h-5 mr-3 flex-shrink-0" fill="currentColor" viewBox="0 0 20 20">
                <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM8.707 7.293a1 1 0 00-1.414 1.414L8.586 10l-1.293 1.293a1 1 0 101.414 1.414L10 11.414l1.293 1.293a1 1 0 001.414-1.414L11.414 10l1.293-1.293a1 1 0 00-1.414-1.414L10 8.586 8.707 7.293z" clip-rule="evenodd"/>
            </svg>
            <span class="font-medium">${message}</span>
        `;
        document.body.appendChild(errorDiv);

        setTimeout(() => {
            if (errorDiv.parentNode) {
                errorDiv.remove();
            }
        }, 5000);
    }

    showNotification(message, type = 'info') {
        Swal.fire({
            title: message,
            icon: type,
            toast: true,
            position: 'top-end',
            showConfirmButton: false,
            timer: 3000,
            timerProgressBar: true,
            background: '#1f2937',
            color: 'white'
        });
    }
}

const ticketSystem = new TicketSalesSystem();
