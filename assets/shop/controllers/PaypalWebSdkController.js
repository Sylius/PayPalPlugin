import { Controller } from '@hotwired/stimulus';
import { loadWebSdkOnce } from '../scripts/paypal-web-sdk';

export default class extends Controller {
    static targets = ['paypalButton', 'payLaterButton'];

    static values = {
        scriptUrl: String,
        instanceConfig: Object,
        currencyCode: String,
        amount: String,
        createOrderUrl: String,
        addToCartFormSelector: String,
        captureOrderUrl: String,
        cancelOrderUrl: String,
        errorUrl: String,
        loadingSelector: String,
        liveFormSelector: String,
        payLaterEnabled: Boolean,
        venmoEnabled: Boolean,
        venmoButtonSelector: String,
    };

    syliusOrderId = null;

    payPalOrderId = null;

    validationFailed = false;

    initialized = false;

    wiredTargets = new Set();

    async connect() {
        try {
            await loadWebSdkOnce(this.scriptUrlValue);

            this.sdkInstance = await window.paypal.createInstance(this.instanceConfigValue);

            await this.refreshEligibility();
        } catch (error) {
            console.error('PayPal Web SDK initialization error:', error);
        } finally {
            this.initialized = true;
        }
    }

    amountValueChanged() {
        if (!this.initialized) {
            return;
        }

        this.refreshEligibility();
    }

    currencyCodeValueChanged() {
        if (!this.initialized) {
            return;
        }

        this.refreshEligibility();
    }

    async refreshEligibility() {
        const eligibilityRequest = { currencyCode: this.currencyCodeValue };
        if (this.hasAmountValue && this.amountValue !== '') {
            eligibilityRequest.amount = this.amountValue;
        }

        let paymentMethods;
        try {
            paymentMethods = await this.sdkInstance.findEligibleMethods(eligibilityRequest);
        } catch (error) {
            console.error('PayPal eligibility check error:', error);

            return;
        }

        try {
            if (!this.wiredTargets.has('paypal') && paymentMethods.isEligible('paypal')) {
                this.wiredTargets.add('paypal');
                this.wireUpButton(this.paypalButtonTarget, this.sdkInstance.createPayPalOneTimePaymentSession(this.buildSessionOptions()));
            }
        } catch (error) {
            console.error('PayPal button setup error:', error);
        }

        try {
            if (
                !this.wiredTargets.has('paylater') &&
                this.payLaterEnabledValue &&
                this.hasPayLaterButtonTarget &&
                paymentMethods.isEligible('paylater')
            ) {
                this.wiredTargets.add('paylater');
                const payLaterDetails = paymentMethods.getDetails('paylater');
                this.payLaterButtonTarget.productCode = payLaterDetails.productCode;
                this.payLaterButtonTarget.countryCode = payLaterDetails.countryCode;
                this.wireUpButton(this.payLaterButtonTarget, this.sdkInstance.createPayLaterOneTimePaymentSession(this.buildSessionOptions()), 'paylater');
            }
        } catch (error) {
            console.error('Pay Later button setup error:', error);
        }

        try {
            const venmoButton = this.venmoEnabledValue ? this.findVenmoButton() : null;
            if (!this.wiredTargets.has('venmo') && venmoButton !== null && paymentMethods.isEligible('venmo')) {
                this.wiredTargets.add('venmo');
                this.wireUpButton(venmoButton, this.sdkInstance.createVenmoOneTimePaymentSession(this.buildSessionOptions()), 'venmo');
            }
        } catch (error) {
            console.error('Venmo button setup error:', error);
        }
    }

    findVenmoButton() {
        if (!this.hasVenmoButtonSelectorValue || this.venmoButtonSelectorValue === '') {
            return null;
        }

        for (let scope = this.element.parentElement; scope !== null; scope = scope.parentElement) {
            const button = scope.querySelector(this.venmoButtonSelectorValue);
            if (button !== null) {
                return button;
            }
        }

        return null;
    }

    buildSessionOptions() {
        return {
            onApprove: this.onApprove.bind(this),
            onCancel: this.onCancel.bind(this),
            onError: this.onError.bind(this),
        };
    }

    wireUpButton(buttonTarget, paymentSession, paymentSource = null) {
        buttonTarget.removeAttribute('hidden');
        buttonTarget.addEventListener('click', async () => {
            if (!this.isAddToCartFormValid()) {
                return;
            }

            this.errorReported = false;

            try {
                await paymentSession.start({ presentationMode: 'auto' }, this.createOrder(paymentSource));
            } catch (error) {
                console.error('paymentSession.start() failed:', error);
                await this.onError(error);
            }
        });
    }

    isAddToCartFormValid() {
        if (!this.hasAddToCartFormSelectorValue || this.addToCartFormSelectorValue === '') {
            return true;
        }

        return document.querySelector(this.addToCartFormSelectorValue)?.reportValidity() ?? false;
    }

    async createOrder(paymentSource = null) {
        this.validationFailed = false;
        this.orderRefused = false;

        const requestInit = { method: 'post' };
        if (this.hasAddToCartFormSelectorValue && this.addToCartFormSelectorValue !== '') {
            requestInit.body = new FormData(document.querySelector(this.addToCartFormSelectorValue));
        }

        const url = new URL(this.createOrderUrlValue, window.location.origin);
        if (paymentSource !== null) {
            url.searchParams.set('paymentSource', paymentSource);
        }

        const response = await fetch(url, requestInit);

        if (response.status === 422) {
            this.validationFailed = true;
            this.renderLiveForm();

            throw new Error('The add to cart form is invalid.');
        }

        if (response.status === 400) {
            this.orderRefused = true;
            window.location.reload();

            throw new Error('The shop refused to create the PayPal order.');
        }

        if (!response.ok) {
            throw new Error(`Could not create the PayPal order (${response.status}).`);
        }

        if (this.hasLoadingSelectorValue && this.loadingSelectorValue !== '') {
            document.querySelector(this.loadingSelectorValue)?.style.setProperty('display', 'block');
        }

        const data = await response.json();
        this.syliusOrderId = data.id;
        this.payPalOrderId = data.orderId;

        return { orderId: data.orderId };
    }

    renderLiveForm() {
        if (!this.hasLiveFormSelectorValue || this.liveFormSelectorValue === '') {
            return;
        }

        const liveFormElement = document.querySelector(this.liveFormSelectorValue);
        if (liveFormElement === null) {
            return;
        }

        liveFormElement.querySelectorAll('input[name], select[name], textarea[name]').forEach((field) => {
            if ((field.type === 'radio' || field.type === 'checkbox') && !field.checked) {
                return;
            }

            field.dispatchEvent(new Event('change', { bubbles: true }));
        });

        this.application.getControllerForElementAndIdentifier(liveFormElement, 'live')?.$render();
    }

    async onApprove(data) {
        const response = await fetch(this.captureOrderUrlValue, {
            method: 'post',
            headers: { 'content-type': 'application/json' },
            body: JSON.stringify({ payPalOrderId: data.orderId, orderId: this.syliusOrderId }),
        });
        const details = await response.json();
        window.location.href = details.return_url;
    }

    async onCancel(data) {
        await fetch(this.cancelOrderUrlValue, {
            method: 'post',
            headers: { 'content-type': 'application/json' },
            body: JSON.stringify({ payPalOrderId: data.orderId }),
        });
        window.location.reload();
    }

    async onError(error) {
        if (this.errorReported) {
            return;
        }
        this.errorReported = true;

        if (this.validationFailed) {
            this.validationFailed = false;

            return;
        }

        if (this.orderRefused) {
            return;
        }

        await fetch(this.errorUrlValue, {
            method: 'post',
            headers: { 'content-type': 'application/json' },
            body: JSON.stringify({ error: String(error), payPalOrderId: this.payPalOrderId }),
        });
        window.location.reload();
    }
}
