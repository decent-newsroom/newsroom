import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static values = { url: String, token: String };

    connect() {
        this.abort = new AbortController();
        this.load(true, 0);
    }

    disconnect() {
        this.abort.abort();
        clearTimeout(this.timer);
    }

    async load(start, attempts) {
        try {
            const response = await fetch(this.urlValue, {
                method: start ? 'POST' : 'GET',
                headers: start ? { 'X-CSRF-Token': this.tokenValue } : {},
                signal: this.abort.signal,
                cache: 'no-store',
            });
            if (response.status === 200) {
                this.element.innerHTML = await response.text();
            } else if (response.status === 204 && attempts < 30) {
                this.timer = setTimeout(() => this.load(false, attempts + 1), 2000);
            }
        } catch (error) {
            if (error.name !== 'AbortError') console.error('Profile metadata request failed', error);
        }
    }
}
