import { Controller } from '@hotwired/stimulus';
import { nip19 } from 'nostr-tools';
import { decodeTarget, fetchEvent, matchesTarget } from './event_fetch.js';

let bookshelfQueue = Promise.resolve();
const delay = ms => new Promise(resolve => setTimeout(resolve, ms));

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

function isScoped(event) {
    return event.tags.some(tag => {
        if (tag[0] === 'h' || tag[0] === 'A') return true;
        if (tag[0] !== 'a') return false;
        const parts = typeof tag[1] === 'string' ? tag[1].split(':') : [];
        if (event.kind === 30040) return parts[0] === '34550';
        return parts.length < 3 || !/^\d+$/.test(parts[0]) || !/^[0-9a-f]{64}$/i.test(parts[1]) || Number(parts[0]) === 34550;
    });
}

function firstTagText(tags, ...names) {
    return tags.find(tag => names.includes(tag[0]) && typeof tag[1] === 'string' && tag[1].trim())?.[1] || '';
}

function noteImages(tags) {
    const images = new Map();
    const alt = firstTagText(tags, 'alt');
    for (const tag of tags) {
        if (tag[0] !== 'imeta') continue;
        const field = name => tag.find(value => typeof value === 'string' && value.startsWith(name + ' '))?.slice(name.length + 1);
        const url = field('url');
        if (!url || !/^https?:\/\//i.test(url) || /[\s\\]/.test(url) || images.has(url)) continue;
        let parsed;
        try { parsed = new URL(url); } catch { continue; }
        if (parsed.username || parsed.password) continue;
        const mime = field('m');
        if (mime ? /^image\//i.test(mime) : /\.(?:avif|gif|jpe?g|png|svg|webp)$/i.test(parsed.pathname)) {
            images.set(url, field('alt') || alt);
        }
    }
    return images;
}

function renderNoteContent(body, content, tags) {
    const images = noteImages(tags);
    const rendered = new Set();
    const appendImage = url => {
        if (rendered.has(url)) return;
        rendered.add(url);
        const image = document.createElement('img');
        image.alt = images.get(url);
        image.loading = 'lazy';
        image.referrerPolicy = 'no-referrer';
        image.src = url;
        body.append(image);
    };
    let start = 0;
    for (const match of content.matchAll(/https?:\/\/[^\s<>"']+/gi)) {
        const url = images.has(match[0]) ? match[0] : match[0].replace(/[.,!?;:)\]}]+$/, '');
        if (!images.has(url)) continue;
        body.append(content.slice(start, match.index));
        appendImage(url);
        start = match.index + url.length;
    }
    body.append(content.slice(start));
    for (const url of images.keys()) appendImage(url);
}

export default class extends Controller {
    static targets = ['button', 'status', 'result', 'prompt'];
    static values = { identifier: String, prepareUrl: String, checkLocal: Boolean, token: String, kinds: Array, labels: Object, automatic: Boolean, coordinate: String, pin: String, relay: String, contentUrl: String };

    connect() {
        if (!this.automaticValue) return;
        this.connected = true;
        bookshelfQueue = bookshelfQueue.then(async () => {
            if (!this.connected) return;
            await this.fetch();
            await delay(1100);
        }).catch(error => console.warn('[event-fetch] Automatic fetch failed', error));
    }

    disconnect() {
        this.connected = false;
        this.operation?.abort();
        this.operation = null;
        this.upload?.abort();
        this.upload = null;
    }

    async fetch() {
        if (this.operation) return;
        this.upload?.abort();
        const operation = new AbortController();
        this.operation = operation;
        this.buttonTarget.disabled = true;
        this.statusTarget.textContent = this.labelsValue.loading;
        this.resultTarget.replaceChildren();
        try {
            let identifier = this.identifierValue;
            let coordinate = null;
            if (this.automaticValue) {
                coordinate = decodeTarget(this.coordinateValue);
                const relays = this.relayValue ? [this.relayValue] : [];
                if (this.pinValue) {
                    identifier = nip19.neventEncode({ id: this.pinValue, relays });
                } else {
                    try { identifier = nip19.naddrEncode({ ...coordinate, relays }); }
                    catch { identifier = this.coordinateValue; }
                }
            }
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
                    this.resultTarget.innerHTML = preview.html;
                    if (this.hasPromptTarget) this.promptTarget.hidden = true;
                    this.statusTarget.textContent = '';
                    return;
                }
            }
            if (this.operation !== operation || operation.signal.aborted) return;
            const result = await fetchEvent(identifier, operation.signal, coordinate?.pubkey);
            if (this.operation !== operation || operation.signal.aborted) return;
            if (result.status !== 'found') {
                this.statusTarget.textContent = this.labelsValue[result.status] || this.labelsValue.failed;
                return;
            }
            if (coordinate && !matchesTarget(result.event, coordinate)) throw new Error('Pinned event does not match its coordinate');
            if (this.automaticValue && isScoped(result.event)) throw new Error('Event is not public');
            const protectedArticle = result.event.kind === 30023 && result.event.tags.some(tag => tag[0] === '-');
            if (!this.automaticValue) this.renderEvent(result.event);
            if (this.hasPromptTarget) this.promptTarget.hidden = true;
            this.statusTarget.textContent = '';
            if (this.kindsValue.includes(result.event.kind) && !protectedArticle) {
                const upload = new AbortController();
                this.upload = upload;
                if (!this.automaticValue) {
                    this.enrich(result.event, upload);
                    return;
                }
                const stored = await this.enrich(result.event, upload);
                if (stored && !this.hasContentUrlValue) this.renderEvent(result.event);
                if (!stored) this.statusTarget.textContent = this.labelsValue.failed;
                else this.buttonTarget.hidden = true;
            } else if (this.automaticValue) {
                this.statusTarget.textContent = this.labelsValue.failed;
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
        return { html, sensitive: response.headers.get('X-Preview-Status') === 'sensitive' };
    }

    renderEvent(event) {
        if (hasSensitiveTags(event.tags)) {
            const disclosure = document.createElement('details');
            const warning = document.createElement('summary');
            warning.textContent = this.labelsValue.warning;
            disclosure.append(warning);
            disclosure.addEventListener('toggle', () => {
                if (disclosure.open && disclosure.childElementCount === 1) disclosure.append(this.eventCard(event));
            });
            this.resultTarget.replaceChildren(disclosure);
        } else {
            this.resultTarget.replaceChildren(this.eventCard(event));
        }
    }

    eventCard(event) {
        const card = document.createElement('article');
        card.className = 'fetched-event';
        const npub = nip19.npubEncode(event.pubkey);
        const byline = document.createElement('a');
        byline.className = 'fetched-event__byline';
        byline.href = '/p/' + npub;
        byline.setAttribute('data-turbo-frame', '_top');
        byline.textContent = npub.slice(0, 12) + '…' + npub.slice(-5);
        card.append(byline);
        const title = firstTagText(event.tags, 'title');
        if (title) {
            const heading = document.createElement('h2');
            heading.textContent = title;
            card.append(heading);
        }
        const body = document.createElement('div');
        body.className = 'fetched-event__body fetched-event__body--plain';
        const content = event.content.trim() ? event.content : firstTagText(event.tags, 'alt', 'summary');
        if (event.kind === 1) renderNoteContent(body, content, event.tags);
        else body.textContent = content;
        if (!title && !content.trim() && !body.childElementCount) {
            const details = document.createElement('a');
            details.href = '/e/' + nip19.noteEncode(event.id);
            details.setAttribute('data-turbo-frame', '_top');
            details.textContent = this.labelsValue.details;
            body.append(details);
        }
        card.append(body);
        return card;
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
            if (this.automaticValue && this.hasContentUrlValue && ['saved', 'duplicate'].includes(body.results[0].status)) {
                const response = await fetch(this.contentUrlValue, { credentials: 'same-origin', cache: 'no-store', signal });
                if (!response.ok || response.redirected || !response.headers.get('Content-Type')?.toLowerCase().startsWith('text/html')) {
                    throw new Error('Reader content unavailable');
                }
                const html = await response.text();
                if (!html.trim() || signal.aborted) return false;
                this.resultTarget.innerHTML = html;
            }
            if (!this.automaticValue && !signal.aborted && event.kind === 1 && ['saved', 'duplicate'].includes(body.results[0].status)) {
                const preview = await this.readLocalPreview(nip19.noteEncode(event.id), signal);
                if (!preview || signal.aborted || this.upload !== upload) return;
                // The authorized warning fragment has no reveal action. Keep the existing disclosure.
                if (preview.sensitive && hasSensitiveTags(event.tags)) return;
                this.resultTarget.innerHTML = preview.html;
            }
            return ['saved', 'duplicate'].includes(body.results[0].status);
        } catch (error) {
            if (!signal.aborted) console.warn('[event-fetch] Index enrichment failed', error);
            return false;
        } finally {
            if (this.upload === upload) this.upload = null;
        }
    }
}
