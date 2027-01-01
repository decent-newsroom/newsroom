import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { SourceTextModule, SyntheticModule, createContext } from 'node:vm';
import test from 'node:test';

const source = await readFile(new URL('../../assets/controllers/ui/bookshelf_picker_controller.js', import.meta.url), 'utf8');
const pubkey = 'a'.repeat(64);
const coordinate = '30040:' + 'b'.repeat(64) + ':part:1';
const bookId = 'c'.repeat(64);
const previous = {
    id: 'd'.repeat(64), identifier: 'My Shelf', created_at: Math.floor(Date.now() / 1000) + 1,
    tags: [['d', 'My Shelf'], ['title', 'Books'], ['a', coordinate + 'A', 'wss://example.test', 'e'.repeat(64)]],
};
const url = '/bookshelf/shelves/' + 'f'.repeat(64);
const submit = { preventDefault() {} };

async function fixture({ mode = 'book', shelves = [], signerKey = pubkey, relays = 1, status = 200, error } = {}) {
    const calls = [], signed = [], redirects = [];
    const signer = {
        async getPublicKey() { return signerKey; },
        async signEvent(event) {
            signed.push(event);
            return { ...event, id: 'f'.repeat(64), sig: '0'.repeat(128) };
        },
    };
    const context = createContext({
        AbortController, URL, document: { addEventListener() {}, removeEventListener() {} },
        window: { location: { assign(link) { redirects.push(link); } } },
        Option: class {
            constructor(text, value, _, selected) { Object.assign(this, { text, value, selected }); }
        },
        fetch: async (target, options) => {
            calls.push({ target, options });
            if (options.method === 'POST') {
                return { ok: status === 200, status, json: async () => error ? { error } : ({ success: true, url, relays_success: relays }) };
            }
            return { ok: true, json: async () => ({ pubkey, shelves: structuredClone(shelves) }) };
        },
    });
    const module = new SourceTextModule(source, { context });
    await module.link(specifier => specifier === '@hotwired/stimulus'
        ? new SyntheticModule(['Controller'], function () { this.setExport('Controller', class {}); }, { context })
        : new SyntheticModule(['getSigner'], function () { this.setExport('getSigner', async () => signer); }, { context }));
    await module.evaluate();
    const picker = new module.namespace.default();
    const select = {
        options: [{ value: '' }], selectedIndex: 0,
        set length(value) { this.options.length = value; },
        get value() { return this.options[this.selectedIndex].value; },
        add(option) { this.options.push(option); if (option.selected) this.selectedIndex = this.options.length - 1; },
    };
    Object.assign(picker, {
        listUrlValue: '/api/bookshelf/shelves', publishUrlValue: '/api/bookshelf/shelves', csrfTokenValue: 'token',
        messagesValue: new Proxy({}, { get: (_, key) => key }),
        element: { open: false }, statusTarget: {}, removeTargets: [{}],
        hasSelectTarget: mode === 'book', selectTarget: select, hasSubmitTarget: mode !== 'remove', submitTarget: {},
        hasTitleTarget: mode !== 'remove', titleTarget: { value: '' }, nameFieldTarget: {},
        hasOpenTarget: mode !== 'book', openTarget: { hidden: true },
        shelfIdValue: previous.id, hasShelfIdValue: mode === 'remove',
        coordinateValue: coordinate, relayValue: 'wss://relay.test', eventIdValue: bookId,
    });
    picker.connect();
    assert.equal(calls.length, 0);
    if (mode !== 'remove') {
        picker.element.open = true;
        await picker.toggle();
    }
    return { picker, select, calls, signed, redirects };
}

test('a new shelf is a kind 30045 directory with its exact d tag and the pinned book', async () => {
    const { picker, calls, select, signed } = await fixture();
    picker.titleTarget.value = '  Žanr: 小説  ';
    await picker.save(submit);
    const { options } = calls[1];
    assert.equal(options.headers['X-CSRF-TOKEN'], 'token');
    const { event, previousId } = JSON.parse(options.body);
    assert.equal(previousId, null);
    assert.equal(event.pubkey, pubkey);
    assert.equal(event.kind, 30045);
    assert.equal(event.content, '');
    assert.deepEqual(event.tags, [['d', '  Žanr: 小説  '], ['a', coordinate, 'wss://relay.test', bookId]]);
    assert.equal(select.value, event.id);
    assert.equal(picker.titleTarget.disabled, true);
    await picker.save(submit);
    assert.equal(picker.statusTarget.textContent, 'alreadyAdded');
    assert.equal(signed.length, 1);
});

test('update appends only one tag, keeps the pin slot without a relay and uses the prior revision', async () => {
    const { picker, calls, signed } = await fixture({ shelves: [previous] });
    assert.equal(picker.titleTarget.disabled, true);
    picker.relayValue = 'https://invalid.test';
    await Promise.all([picker.save(submit), picker.save(submit)]);
    const { previousId, event } = JSON.parse(calls[1].options.body);
    assert.equal(previousId, previous.id);
    assert.ok(event.created_at > previous.created_at);
    assert.deepEqual(event.tags, [...previous.tags, ['a', coordinate, '', bookId]]);
    await picker.save(submit);
    assert.equal(signed.length, 1);
});

test('Nook creates an empty shelf and navigates to its new revision', async () => {
    const { picker, calls, redirects } = await fixture({ mode: 'nook' });
    picker.titleTarget.value = 'roots';
    await picker.save(submit);
    assert.deepEqual(JSON.parse(calls[1].options.body).event.tags, [['d', 'roots']]);
    assert.deepEqual(redirects, [url]);
});

test('blank, reserved and duplicate identifiers never prompt a signature', async () => {
    const { picker, signed, select } = await fixture({ shelves: [previous] });
    select.selectedIndex = 0;
    picker.select();
    assert.equal(picker.titleTarget.disabled, false);
    for (const [value, message] of [['  ', 'invalid'], ['my-book-collection', 'reserved'],
        ['root', 'reserved'], [' RooT ', 'reserved'], ['My Shelf', 'duplicate']]) {
        picker.titleTarget.value = value;
        await picker.save(submit);
        assert.equal(picker.statusTarget.textContent, message);
    }
    assert.equal(signed.length, 0);
});

test('wrong signer and a full shelf are rejected before signing', async () => {
    for (const options of [{ signerKey: bookId, shelves: [previous] },
        { shelves: [{ ...previous, tags: [previous.tags[0], ...Array(500).fill(previous.tags[2])] }] }]) {
        const { picker, signed, calls } = await fixture(options);
        await picker.save(submit);
        assert.equal(signed.length, 0);
        assert.equal(calls.length, 1);
    }
});

test('conflict prevents repeated signing until the user reloads the choices', async () => {
    const { picker, signed } = await fixture({ shelves: [previous], status: 409 });
    await picker.save(submit);
    assert.equal(picker.statusTarget.textContent, 'conflict');
    await picker.save(submit);
    assert.equal(signed.length, 1);
    await picker.toggle();
    assert.equal(picker.submitTarget.disabled, false);
});

test('a taken name keeps the form usable and an unrelated conflict does not', async () => {
    const { picker, signed } = await fixture({ mode: 'nook', status: 409, error: 'name_taken' });
    picker.titleTarget.value = 'Folder';
    await picker.save(submit);
    assert.equal(picker.statusTarget.textContent, 'duplicate');
    assert.equal(picker.ready, true);
    assert.equal(picker.submitTarget.disabled, false);
    await picker.save(submit);
    assert.equal(signed.length, 2);
    const stale = await fixture({ mode: 'nook', status: 409, error: 'shelf_conflict' });
    stale.picker.titleTarget.value = 'Folder';
    await stale.picker.save(submit);
    assert.equal(stale.picker.statusTarget.textContent, 'conflict');
    assert.equal(stale.picker.ready, false);
});

test('options use the display title while an existing root shelf stays editable', async () => {
    const root = { ...previous, identifier: 'root', title: 'Essays', tags: [['d', 'root'], ['title', 'Essays']] };
    const { picker, select, signed } = await fixture({ shelves: [root, previous] });
    assert.deepEqual(select.options.slice(1).map(option => option.text), ['Essays', 'My Shelf']);
    await picker.save(submit);
    assert.equal(signed.length, 1);
    assert.deepEqual([...signed[0].tags].slice(0, 2), root.tags);
    assert.equal(select.options[1].text, 'Essays');
});

test('an overlong book identifier is rejected before signing, counting code points', async () => {
    for (const [length, expected] of [[512, 1], [513, 0]]) {
        const { picker, signed } = await fixture({ shelves: [previous] });
        picker.coordinateValue = '30040:' + 'b'.repeat(64) + ':' + '𝒳'.repeat(length);
        await picker.save(submit);
        assert.equal(signed.length, expected);
        assert.equal(picker.statusTarget.textContent, expected ? 'added' : 'failed');
    }
});

const remove = { ...submit, currentTarget: {
    getAttribute: name => name.endsWith('coordinate-param') ? coordinate : bookId,
} };

test('removal omits one matching reference and preserves other pins and metadata', async () => {
    for (const reference of [['a', coordinate, '', bookId], ['e', bookId]]) {
        const kept = [...previous.tags, ['a', coordinate, '', '2'.repeat(64)]];
        const shelf = { ...previous, tags: [...kept, reference] };
        const { picker, calls, redirects } = await fixture({ mode: 'remove', shelves: [shelf], relays: 0 });
        await picker.remove(remove);
        const { previousId, event } = JSON.parse(calls[1].options.body);
        assert.equal(previousId, previous.id);
        assert.deepEqual(event.tags, kept);
        assert.equal(picker.statusTarget.textContent, 'local');
        assert.equal(picker.openTarget.href, url);
        assert.equal(picker.openTarget.hidden, false);
        assert.equal(picker.removeTargets[0].disabled, true);
        assert.deepEqual(redirects, []);
    }
});

test('removal matches only the signed shape of a pinned, unpinned or event reference', async () => {
    const pinned = ['a', coordinate, '', bookId], unpinned = ['a', coordinate], exact = ['e', bookId];
    const tags = [['d', 'My Shelf'], unpinned, exact, pinned];
    for (const [coordinateParam, eventId, removed] of [[coordinate, bookId, pinned], [coordinate, null, unpinned], [null, bookId, exact]]) {
        const { picker, signed } = await fixture({ mode: 'remove', shelves: [{ ...previous, tags }] });
        await picker.remove({ ...submit, currentTarget: {
            getAttribute: name => name.endsWith('coordinate-param') ? coordinateParam : eventId,
        } });
        assert.deepEqual(signed[0].tags, tags.filter(tag => tag !== removed));
    }
});

test('a stale shelf cannot remove from a newer revision', async () => {
    const { picker, signed } = await fixture({ mode: 'remove', shelves: [{ ...previous, id: '0'.repeat(64) }] });
    await picker.remove(remove);
    assert.equal(picker.statusTarget.textContent, 'conflict');
    assert.equal(signed.length, 0);
});
