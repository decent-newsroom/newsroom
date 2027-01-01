import { Controller } from '@hotwired/stimulus';
import { getSigner } from '../nostr/signer_manager.js';

const HEX_ID = /^[a-f0-9]{64}$/i;
const MAX_BOOKS = 500;
const MAX_IDENTIFIER_LENGTH = 512;
const COORDINATE_PREFIX_LENGTH = '30040:'.length + 64 + ':'.length;

function bookCoordinate(value) {
    // The identifier after the second colon is opaque, including any more colons.
    const parts = /^30040:([a-f0-9]{64}):(.+)$/is.exec(value);
    return parts ? `30040:${parts[1].toLowerCase()}:${parts[2]}` : null;
}

function slugifyTitle(value) {
    return String(value)
        .normalize('NFKD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase()
        .trim()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '')
        .slice(0, MAX_IDENTIFIER_LENGTH);
}

function bookTag(coordinate, relay, eventId) {
    const tag = ['a', coordinate];
    let hint = '';
    try {
        if (['ws:', 'wss:'].includes(new URL(relay).protocol)) hint = relay;
    } catch { /* A missing hint doesn't invalidate the book. */ }
    if (hint || eventId) tag.push(hint);
    if (eventId) tag.push(eventId.toLowerCase());
    return tag;
}

export default class extends Controller {
    static targets = ['select', 'nameField', 'title', 'identifierHint', 'submit', 'status', 'open', 'remove'];
    static values = {
        listUrl: String, publishUrl: String, csrfToken: String, messages: Object,
        coordinate: String, eventId: String, relay: String, shelfId: String,
    };

    connect() {
        this.session = new AbortController();
        this.outside = event => {
            if (!this.element.contains(event.target)) this.element.open = false;
        };
        this.ready = false;
        this.busy = false;
        this.syncControls();
        if (this.element.open) this.toggle();
    }

    disconnect() {
        this.session.abort();
        document.removeEventListener('click', this.outside);
    }

    close() {
        this.element.open = false;
        this.element.querySelector('summary')?.focus();
    }

    async toggle() {
        if (!this.element.open) {
            document.removeEventListener('click', this.outside);
            return;
        }
        document.addEventListener('click', this.outside);
        if (this.busy) return;

        if (this.hasOpenTarget) this.openTarget.hidden = true;
        this.ready = false;
        this.busy = true;
        this.syncControls();
        const { signal } = this.session;
        try {
            await this.load(signal);
            if (signal.aborted) return;
            this.ready = true;
            if (this.hasSelectTarget) {
                // Keep the new-shelf option rendered and translated by Twig.
                const select = this.selectTarget;
                select.length = 1;
                for (const shelf of this.shelves) {
                    select.add(new Option(shelf.title || shelf.identifier, shelf.id));
                }
                select.selectedIndex = this.shelves.length ? 1 : 0;
            }
            this.select();
        } catch {
            if (!signal.aborted) this.show('loadFailed');
        } finally {
            if (!signal.aborted) this.finish();
        }
    }

    async load(signal) {
        this.show('loading');
        const response = await fetch(this.listUrlValue, {
            signal, cache: 'no-store', headers: { Accept: 'application/json' },
        });
        if (!response.ok || response.redirected) throw new Error('Shelf lookup failed');
        const { pubkey, shelves } = await response.json();
        if (!HEX_ID.test(pubkey) || !Array.isArray(shelves)) throw new Error('Invalid shelf response');
        if (signal.aborted) return;
        this.pubkey = pubkey;
        this.shelves = shelves;
    }

    select() {
        const isNew = !this.hasSelectTarget || !this.selectTarget.value;
        this.nameFieldTarget.hidden = !isNew;
        this.titleTarget.disabled = !isNew;
        this.show(this.hasSelectTarget && !this.shelves.length ? 'empty' : null);
    }

    slugifyTitle() {
        const title = this.titleTarget.value.trim();
        const identifier = slugifyTitle(title);
        this.identifierHintTarget.textContent = identifier
            ? this.messagesValue.dTagHint.replace('%dtag%', identifier)
            : '';
    }

    async save(event) {
        event.preventDefault();
        if (this.busy || !this.ready) return;
        const selected = this.hasSelectTarget ? this.selectTarget.value : '';
        const shelf = selected ? this.shelves.find(item => item.id === selected) : null;
        if (selected && !shelf) return this.show('conflict');

        const title = this.titleTarget.value.trim();
        const identifier = shelf ? shelf.identifier : slugifyTitle(title);
        if (!identifier.trim() || Array.from(identifier).length > MAX_IDENTIFIER_LENGTH || identifier.includes('\0')) {
            return this.show('invalid');
        }
        if (identifier === 'my-book-collection'
            || (!shelf && identifier.trim().toLowerCase() === 'root')) return this.show('reserved');
        if (!shelf && this.shelves.some(item => item.identifier === identifier)) return this.show('duplicate');

        const tags = shelf ? [...shelf.tags] : [['d', identifier], ['title', title]];
        if (this.hasSelectTarget) {
            const coordinate = bookCoordinate(this.coordinateValue);
            const id = this.eventIdValue;
            if (!coordinate || (id && !HEX_ID.test(id))
                || Array.from(coordinate).length > COORDINATE_PREFIX_LENGTH + MAX_IDENTIFIER_LENGTH) {
                return this.show('failed');
            }
            const books = tags.filter(tag => tag[0] === 'a' || tag[0] === 'e');
            if (books.some(([name, value]) => name === 'a'
                ? bookCoordinate(value) === coordinate
                : id && value.toLowerCase() === id.toLowerCase())) return this.show('alreadyAdded');
            if (books.length >= MAX_BOOKS) return this.show('limit');
            tags.push(bookTag(coordinate, this.relayValue, id));
        }
        this.busy = true;
        this.syncControls();
        await this.publish(tags, shelf, this.session.signal);
    }

    async remove(event) {
        event.preventDefault();
        if (this.busy || this.stale) return;
        const button = event.currentTarget;
        const coordinate = bookCoordinate(button.getAttribute('data-ui--bookshelf-picker-coordinate-param'));
        const id = button.getAttribute('data-ui--bookshelf-picker-event-id-param')?.toLowerCase();
        this.busy = true;
        this.syncControls();
        const { signal } = this.session;
        try {
            await this.load(signal);
        } catch {
            if (!signal.aborted) {
                this.show('loadFailed');
                this.finish();
            }
            return;
        }
        if (signal.aborted) return;
        const shelf = this.shelves.find(item => item.id === this.shelfIdValue);
        const isBook = (name, value) => name === 'a' && coordinate && bookCoordinate(value) === coordinate;
        // Prefer the exact signed revision over an unpinned reference to the same book.
        const index = [
            ([name, value, , pin]) => isBook(name, value) && id && pin?.toLowerCase() === id,
            ([name, value]) => name === 'e' && id && value.toLowerCase() === id,
            ([name, value, , pin]) => isBook(name, value) && !pin,
        ].map(matches => shelf?.tags.findIndex(matches) ?? -1).find(position => position >= 0) ?? -1;
        if (index < 0) {
            this.show('conflict');
            this.stale = true;
            this.finish();
            return;
        }
        await this.publish(shelf.tags.filter((_, position) => position !== index), shelf, signal);
    }

    async publish(tags, shelf, signal) {
        this.show('signing');
        let failure = 'signer';
        try {
            const signer = await getSigner();
            const pubkey = await signer.getPublicKey();
            if (signal.aborted) return;
            if (pubkey !== this.pubkey) return this.show('signer');
            const event = await signer.signEvent({
                pubkey, kind: 30045, tags, content: '',
                created_at: Math.max(Math.floor(Date.now() / 1000), (shelf?.created_at ?? 0) + 1),
            });
            if (signal.aborted) return;
            failure = 'failed';
            const response = await fetch(this.publishUrlValue, {
                method: 'POST', signal,
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': this.csrfTokenValue },
                body: JSON.stringify({ event, previousId: shelf?.id ?? null }),
            });
            if (signal.aborted) return;
            if (response.status === 409) {
                const error = (await response.json().catch(() => null))?.error;
                if (signal.aborted) return;
                if (error === 'name_taken') return this.show('duplicate');
                this.ready = false;
                this.stale = true;
                return this.show('conflict');
            }
            if (!response.ok || response.redirected) return this.show('failed');
            const result = await response.json();
            if (signal.aborted) return;
            if (!result.success) return this.show('failed');

            const local = result.relays_success === 0;
            const success = this.hasSelectTarget ? 'added' : this.hasShelfIdValue ? 'removed' : 'created';
            this.show(local ? 'local' : success);
            if (this.hasSelectTarget) {
                this.updateSelection(shelf, event);
                return;
            }
            this.ready = false;
            this.stale = true;
            if (this.hasTitleTarget) this.titleTarget.value = '';
            if (local) {
                this.openTarget.href = result.url;
                this.openTarget.hidden = false;
            } else {
                window.location.assign(result.url);
            }
        } catch {
            if (!signal.aborted) this.show(failure);
        } finally {
            if (!signal.aborted) this.finish();
        }
    }

    updateSelection(shelf, event) {
        const identifier = shelf?.identifier ?? event.tags[0][1];
        const updated = { id: event.id, identifier, tags: event.tags, created_at: event.created_at };
        if (shelf) {
            Object.assign(shelf, updated);
            this.selectTarget.options[this.selectTarget.selectedIndex].value = event.id;
        } else {
            this.shelves.push(updated);
            this.selectTarget.add(new Option(identifier, event.id, false, true));
            this.titleTarget.value = '';
            if (this.hasIdentifierHintTarget) this.identifierHintTarget.textContent = '';
            this.titleTarget.disabled = true;
            this.nameFieldTarget.hidden = true;
        }
    }

    finish() {
        this.busy = false;
        this.syncControls();
    }

    syncControls() {
        if (this.hasSubmitTarget) this.submitTarget.disabled = this.busy || !this.ready;
        if (this.hasSelectTarget) this.selectTarget.disabled = this.busy || !this.ready;
        if (this.hasTitleTarget) this.titleTarget.readOnly = this.busy;
        for (const button of this.removeTargets) button.disabled = this.busy || this.stale;
    }

    show(key) {
        this.statusTarget.textContent = key ? this.messagesValue[key] : '';
    }
}
