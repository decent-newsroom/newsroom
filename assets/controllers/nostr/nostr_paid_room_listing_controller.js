import { Controller } from '@hotwired/stimulus';
import { getSigner } from './signer_manager.js';

export default class extends Controller {
    static targets = ['button', 'status'];
    static values = {
        event: String,
        owner: String,
        url: String,
        token: String,
        success: String,
        failure: String,
    };

    async publish() {
        this.buttonTarget.disabled = true;
        this.statusTarget.textContent = '';

        try {
            const signer = await getSigner();
            const pubkey = (await signer.getPublicKey()).toLowerCase();
            if (pubkey !== this.ownerValue.toLowerCase()) {
                throw new Error('The connected signer does not own this listing');
            }

            const event = JSON.parse(this.eventValue);
            event.pubkey = pubkey;
            event.created_at = Math.floor(Date.now() / 1000);
            const signed = await signer.signEvent(event);

            const response = await fetch(this.urlValue, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': this.tokenValue,
                },
                body: JSON.stringify({ event: signed }),
            });
            const result = await response.json().catch(() => ({ success: false }));
            if (!response.ok || !result.success) {
                throw new Error(result.error || 'Publication failed');
            }

            this.statusTarget.textContent = this.successValue;
        } catch (error) {
            this.statusTarget.textContent =
                `${this.failureValue}${error instanceof Error && error.message ? ` ${error.message}` : ''}`;
        } finally {
            this.buttonTarget.disabled = false;
        }
    }
}
