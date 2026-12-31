/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { fetchRecentCollections } from './event_fetch.js';

const WINDOW_SECONDS = 30 * 24 * 60 * 60;
const RETRY_INTERVAL_MS = 15 * 60 * 1000;
const MAX_UPLOAD_BYTES = 950000;

export default class extends Controller {
    static values = { pubkey: String, token: String };
    static targets = ['notice'];

    connect() {
        if (!/^[0-9a-f]{64}$/.test(this.pubkeyValue)) return;
        const key = `reading-nook-recent:${this.pubkeyValue}`;
        try {
            const last = Number(sessionStorage.getItem(key));
            if (last > Date.now() - RETRY_INTERVAL_MS) return;
            sessionStorage.setItem(key, String(Date.now()));
        } catch { /* Continue without session storage. */ }
        this.operation = new AbortController();
        this.timer = setTimeout(() => this.discover(this.operation), 1500);
    }

    disconnect() {
        clearTimeout(this.timer);
        this.operation?.abort();
        this.operation = null;
    }

    async discover(operation) {
        try {
            const result = await fetchRecentCollections(
                this.pubkeyValue, operation.signal, Math.floor(Date.now() / 1000) - WINDOW_SECONDS,
            );
            if (operation.signal.aborted || result.status !== 'found') return;
            const events = [];
            for (const event of result.events) {
                const candidate = [...events, event];
                if (new TextEncoder().encode(JSON.stringify({ events: candidate })).length > MAX_UPLOAD_BYTES) continue;
                events.push(event);
            }
            if (events.length === 0) return;
            const response = await fetch('/api/events/enrich', {
                method: 'POST', credentials: 'same-origin', cache: 'no-store', signal: operation.signal,
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': this.tokenValue },
                body: JSON.stringify({ events }),
            });
            if (!response.ok || response.redirected) return;
            const body = await response.json();
            if (!operation.signal.aborted && this.operation === operation && Array.isArray(body.results)
                && body.results.some(item => item.status === 'saved')) this.noticeTarget.hidden = false;
        } catch (error) {
            if (!operation.signal.aborted) console.warn('[reading-nook] Recent collection lookup failed', error);
        }
    }

    refresh() {
        window.location.reload();
    }
}
