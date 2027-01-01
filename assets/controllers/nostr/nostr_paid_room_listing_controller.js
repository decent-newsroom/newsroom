import { Controller } from '@hotwired/stimulus';
import { getSigner } from './signer_manager.js';

export default class extends Controller {
    static targets = ['button', 'status'];
    static values = { event: String, owner: String, url: String, token: String, success: String, failure: String };

    async publish() {
        this.buttonTarget.disabled = true;
        this.statusTarget.textContent = '';
        try {
            const signer = await getSigner();
            const pubkey = await signer.getPublicKey();
            if (pubkey !== this.ownerValue) throw new Error('Signer does not match the room owner');
            const event = JSON.parse(this.eventValue);
            event.pubkey = pubkey;
            event.created_at = Math.floor(Date.now() / 1000);
            const signed = await signer.signEvent(event);
            const response = await fetch(this.urlValue, {
                method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': this.tokenValue },
                body: JSON.stringify({ event: signed }),
            });
            if (!response.ok || !(await response.json()).success) throw new Error('Publication failed');
            this.statusTarget.textContent = this.successValue;
        } catch (_) {
            this.statusTarget.textContent = this.failureValue;
        } finally {
            this.buttonTarget.disabled = false;
        }
    }
}
