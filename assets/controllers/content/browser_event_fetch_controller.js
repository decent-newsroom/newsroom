import { Controller } from '@hotwired/stimulus';
import { decodeTarget, fetchEvent, matchesTarget } from './event_fetch.js';

function hasSensitiveTags(tags) {
    return tags.some(tag => {
        const value = typeof tag[1] === 'string' ? tag[1].toLowerCase() : '';
        const namespace = typeof tag[2] === 'string' ? tag[2].toLowerCase() : '';
        return tag[0] === 'content-warning'
            || (tag[0] === 'L' && ['nsfw', 'content-warning'].includes(value))
            || (tag[0] === 'l' && ['nsfw', 'content-warning'].includes(namespace))
            || (tag[0] === 't' && ['nsfw', 'adult', 'explicit', '18+', 'nsfl'].includes(value));
    });
}

export default class extends Controller {
    static targets = ['button', 'status', 'result', 'prompt'];
    static values = { identifier: String, prepareUrl: String, checkLocal: Boolean, token: String, kinds: Array, labels: Object };

    disconnect() {
        this.operation?.abort();
        this.operation = null;
        this.upload?.abort();
        this.upload = null;
    }

    async fetch() {
        if (this.operation) return;
        const operation = new AbortController();
        this.operation = operation;
        this.buttonTarget.disabled = true;
        this.statusTarget.textContent = this.labelsValue.loading;
        this.resultTarget.replaceChildren();
        try {
            let identifier = this.identifierValue;
            let coordinate = null;
            if (this.hasPrepareUrlValue) {
                const response = await fetch(this.prepareUrlValue, {
                    credentials: 'same-origin', cache: 'no-store', signal: operation.signal,
                    headers: { Accept: 'application/json' },
                });
                if (!response.ok || response.redirected) throw new Error('Fetch unavailable');
                const preparation = await response.json();
                if (preparation.status !== 'fetchable' || typeof preparation.identifier !== 'string'
                    || typeof preparation.coordinateIdentifier !== 'string') throw new Error('Fetch unavailable');
                identifier = preparation.identifier;
                coordinate = decodeTarget(preparation.coordinateIdentifier);
            } else if (this.checkLocalValue) {
                const preview = await this.readLocalPreview(identifier, operation.signal);
                if (operation.signal.aborted) return;
                if (preview) {
                    this.resultTarget.innerHTML = preview;
                    if (this.hasPromptTarget) this.promptTarget.hidden = true;
                    this.statusTarget.textContent = '';
                    return;
                }
            }
            if (this.operation !== operation || operation.signal.aborted) return;
            const result = await fetchEvent(identifier, operation.signal);
            if (this.operation !== operation || operation.signal.aborted) return;
            if (result.status !== 'found') {
                this.statusTarget.textContent = this.labelsValue[result.status] || this.labelsValue.failed;
                return;
            }
            if (coordinate && !matchesTarget(result.event, coordinate)) throw new Error('Pinned event does not match its coordinate');
            this.renderEvent(result.event);
            if (this.hasPromptTarget) this.promptTarget.hidden = true;
            this.statusTarget.textContent = this.labelsValue.found;
            const protectedArticle = result.event.kind === 30023 && result.event.tags.some(tag => tag[0] === '-');
            if (this.kindsValue.includes(result.event.kind) && !protectedArticle) {
                this.upload?.abort();
                const upload = new AbortController();
                this.upload = upload;
                this.enrich(result.event, upload);
            }
        } catch (error) {
            if (this.operation === operation && !operation.signal.aborted) {
                this.statusTarget.textContent = this.labelsValue.invalid;
            }
        } finally {
            if (this.operation === operation) {
                this.operation = null;
                this.buttonTarget.disabled = false;
            }
        }
    }

    async readLocalPreview(identifier, signal) {
        const type = identifier.split('1', 1)[0];
        if (!['note', 'nevent', 'naddr'].includes(type)) throw new Error('Invalid preview identifier');
        const response = await fetch('/api/preview/', {
            method: 'POST', credentials: 'same-origin', cache: 'no-store', signal,
            headers: { 'Content-Type': 'application/json', Accept: 'text/html, application/json' },
            body: JSON.stringify({ identifier, type, decoded: { bech: identifier, type }, inlineFetch: true }),
        });
        const contentType = response.headers.get('Content-Type')?.split(';')[0].trim().toLowerCase();
        if (!response.ok || response.redirected) throw new Error('Preview unavailable');
        if (contentType === 'application/json') {
            const result = await response.json();
            if (result.status !== 'fetchable' || result.identifier !== identifier) throw new Error('Invalid fetch target');
            return null;
        }
        if (contentType !== 'text/html') throw new Error('Unexpected preview response');
        const html = await response.text();
        if (!html.trim()) throw new Error('Empty preview');
        return html;
    }

    renderEvent(event) {
        const root = document.createElement('article');
        const title = event.tags.find(tag => tag[0] === 'title' && tag[1])?.[1];
        if (title) {
            const heading = document.createElement('h2');
            heading.textContent = title;
            root.append(heading);
        }
        const meta = document.createElement('p');
        meta.textContent = `${this.labelsValue.author}: ${event.pubkey} · ${this.labelsValue.kind}: ${event.kind} · ${event.id}`;
        root.append(meta);
        const body = document.createElement('pre');
        body.textContent = event.content || event.tags.find(tag => tag[0] === 'alt')?.[1] || '';
        root.append(body);
        const tags = document.createElement('details');
        const summary = document.createElement('summary');
        summary.textContent = this.labelsValue.tags;
        const values = document.createElement('pre');
        values.textContent = JSON.stringify(event.tags, null, 2);
        tags.append(summary, values);
        root.append(tags);
        if (hasSensitiveTags(event.tags)) {
            const disclosure = document.createElement('details');
            const warning = document.createElement('summary');
            warning.textContent = this.labelsValue.warning;
            disclosure.append(warning, root);
            this.resultTarget.replaceChildren(disclosure);
        } else {
            this.resultTarget.replaceChildren(root);
        }
    }

    async enrich(event, upload) {
        const signal = upload.signal;
        try {
            const response = await fetch('/api/events/enrich', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': this.tokenValue },
                body: JSON.stringify({ events: [event] }),
                signal,
            });
            if (!response.ok) throw new Error(`HTTP ${response.status}`);
            const body = await response.json();
            if (!Array.isArray(body.results) || body.results.length !== 1 || body.results.some(result =>
                !['saved', 'duplicate', 'suppressed', 'unsupported'].includes(result.status)
                || result.article === 'failed' || result.graph === 'failed')) {
                throw new Error('Event was not fully indexed');
            }
        } catch (error) {
            if (!signal.aborted) console.warn('[event-fetch] Index enrichment failed', error);
        } finally {
            if (this.upload === upload) this.upload = null;
        }
    }
}
