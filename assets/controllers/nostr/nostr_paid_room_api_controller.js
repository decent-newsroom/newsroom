import { Controller } from '@hotwired/stimulus';
import { getSigner } from './signer_manager.js';

export default class extends Controller {
    static targets = ['button', 'status', 'invoice', 'reference'];
    static values = {
        roomId: Number,
        price: Number,
        start: String,
        pending: String,
        settled: String,
        failed: String,
        signing: String,
        free: String,
        invoice: String,
        reference: String,
    };

    disconnect() {
        clearTimeout(this.pollTimer);
    }

    async start() {
        clearTimeout(this.pollTimer);
        this.buttonTarget.disabled = true;
        this.statusTarget.textContent = '';
        this.invoiceTarget.hidden = true;
        this.referenceTarget.hidden = true;

        try {
            const signer = await getSigner();
            if (this.priceValue === 0) {
                const url = new URL(`/api/rooms/${this.roomIdValue}/cordn`, window.location.origin).toString();
                const data = await this.request(signer, url, 'GET');
                this.statusTarget.textContent = this.freeValue;
                this.showReference(data);
                return;
            }

            const checkout = new URL('/api/admissions', window.location.origin);
            checkout.searchParams.set('room', String(this.roomIdValue));
            const url = checkout.toString();
            const data = await this.request(signer, url, 'POST');
            if (data.group_reference) {
                this.statusTarget.textContent = this.settledValue;
                this.showReference(data);
                return;
            }
            if (data.id) {
                await this.poll(signer, data);
            } else {
                throw new Error('Admission was not created');
            }
        } catch (_) {
            this.statusTarget.textContent = this.signingValue;
        } finally {
            this.buttonTarget.disabled = false;
        }
    }

    async request(signer, url, method) {
        const unique = globalThis.crypto?.randomUUID?.() ?? `${Date.now()}-${Math.random()}`;
        const event = await signer.signEvent({
            kind: 27235,
            created_at: Math.floor(Date.now() / 1000),
            tags: [['u', url], ['method', method], ['t', unique]],
            content: '',
        });
        const response = await fetch(url, {
            method,
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                Authorization: `Nostr ${btoa(JSON.stringify(event))}`,
            },
        });
        const data = await response.json().catch(() => ({}));
        if (!response.ok) {
            if (response.status === 409 && data.reference_endpoint) {
                return this.request(signer, new URL(data.reference_endpoint, window.location.origin).toString(), 'GET');
            }
            throw new Error(data.error || this.failedValue);
        }
        return data;
    }

    async poll(signer, initial) {
        let data = initial;
        for (let attempt = 0; attempt < 30; attempt += 1) {
            if (data.invoice) {
                this.statusTarget.textContent = this.pendingValue;
                this.invoiceTarget.hidden = false;
                this.invoiceTarget.textContent = `${this.invoiceValue}\n${data.invoice}`;
                await this.tryWebLN(data.invoice);
            }
            if (data.group_reference) {
                this.statusTarget.textContent = this.settledValue;
                this.showReference(data);
                return;
            }
            if (data.payment_status && ['expired', 'failed'].includes(data.payment_status)) {
                this.statusTarget.textContent = this.failedValue;
                return;
            }
            await new Promise(resolve => {
                this.pollTimer = setTimeout(resolve, 5000);
            });
            const url = new URL(`/api/admissions/${data.id}`, window.location.origin).toString();
            data = await this.request(signer, url, 'GET');
        }
        this.statusTarget.textContent = this.pendingValue;
    }

    async tryWebLN(invoice) {
        if (!window.webln) return;
        try {
            await window.webln.enable();
            await window.webln.sendPayment(invoice);
        } catch (_) {
            // The invoice remains visible for manual payment.
        }
    }

    showReference(data) {
        const reference = data.group_reference;
        if (!reference) return;
        this.referenceTarget.hidden = false;
        this.referenceTarget.textContent = `${this.referenceValue}\n${reference}`;
    }
}
