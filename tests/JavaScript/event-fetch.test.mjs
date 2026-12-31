import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { webcrypto } from 'node:crypto';
import { SourceTextModule, SyntheticModule, createContext, runInContext } from 'node:vm';
import test from 'node:test';

const utilitySource = await readFile(new URL('../../assets/controllers/content/event_fetch.js', import.meta.url), 'utf8');
const controllerSource = await readFile(new URL('../../assets/controllers/content/browser_event_fetch_controller.js', import.meta.url), 'utf8');
const id = 'a'.repeat(64), author = 'b'.repeat(64);
const makeEvent = (overrides = {}) => ({
    id, pubkey: author, kind: 1, created_at: 10, tags: [], content: 'hello',
    sig: 'c'.repeat(128), ...overrides,
});

async function utilityFixture({ decoded = { type: 'note', data: id }, onSend, signer, storedRelays = [], timers = { setTimeout, clearTimeout } } = {}) {
    const sockets = [];
    class Socket {
        constructor(url) {
            this.url = url;
            sockets.push(this);
            queueMicrotask(() => this.onopen?.());
        }
        send(data) { onSend?.(this, JSON.parse(data)); }
        close() { this.closed = true; }
        receive(frame) { this.onmessage?.({ data: JSON.stringify(frame) }); }
    }
    const context = createContext({ URL, WebSocket: Socket, AbortController, ...timers, console,
        fetch: async () => ({ ok: true, redirected: false, json: async () => ({ relays: storedRelays }) }) });
    const dependencies = {
        'nostr-tools': {
            nip19: { decode: () => decoded },
            getEventHash: event => event.hash ?? event.id,
            verifyEvent: event => event.valid !== false,
        },
        '../nostr/signer_manager.js': { getSigner: async () => {
            if (!signer) throw new Error('No signer');
            return signer;
        } },
    };
    const module = new SourceTextModule(utilitySource, { context });
    await module.link(specifier => {
        const values = dependencies[specifier];
        return new SyntheticModule(Object.keys(values), function () {
            for (const [key, value] of Object.entries(values)) this.setExport(key, value);
        }, { context });
    });
    await module.evaluate();
    return { api: module.namespace, sockets };
}

test('recent collection discovery verifies author, kind, timestamp, signature and latest revision', async () => {
    const now = Math.floor(Date.now() / 1000);
    const fixture = await utilityFixture({
        storedRelays: ['wss://one.example.org'],
        onSend: (socket, frame) => {
            assert.deepEqual(frame[2].authors, [author]);
            assert.ok(frame[2].kinds.includes(30045));
            assert.ok(frame[2].kinds.includes(30042));
            assert.equal(frame[2].since, now - 1000);
            queueMicrotask(() => {
                for (const event of [
                    makeEvent({ id: '1'.repeat(64), kind: 30045, created_at: now - 10, tags: [['d', 'books']] }),
                    makeEvent({ id: '2'.repeat(64), kind: 30045, created_at: now - 5, tags: [['d', 'books']] }),
                    makeEvent({ id: '3'.repeat(64), kind: 10003, created_at: now - 3 }),
                    makeEvent({ id: '4'.repeat(64), pubkey: 'e'.repeat(64), kind: 30045, created_at: now, tags: [['d', 'foreign']] }),
                    makeEvent({ id: '5'.repeat(64), kind: 30024, created_at: now, tags: [['d', 'draft']] }),
                    makeEvent({ id: '6'.repeat(64), kind: 30045, created_at: now, valid: false, tags: [['d', 'invalid']] }),
                    makeEvent({ id: '7'.repeat(64), kind: 30045, created_at: now - 1001, tags: [['d', 'old']] }),
                ]) socket.receive(['EVENT', frame[1], event]);
                socket.receive(['EOSE', frame[1]]);
            });
        },
    });
    const result = await fixture.api.fetchRecentCollections(author, new AbortController().signal, now - 1000);
    assert.equal(result.status, 'found');
    assert.deepEqual(Array.from(result.events, event => event.id), ['3'.repeat(64), '2'.repeat(64)]);
    assert.ok(fixture.sockets.every(socket => socket.closed));
});

test('recent background lookup does not prompt a signer for relay authentication', async () => {
    let signerCalls = 0;
    const fixture = await utilityFixture({
        storedRelays: ['wss://one.example.org'],
        signer: { getPublicKey: async () => { signerCalls++; return author; } },
        onSend: (socket, frame) => queueMicrotask(() => {
            socket.receive(['AUTH', 'challenge']);
            socket.receive(['CLOSED', frame[1], 'auth-required: sign in']);
        }),
    });
    const result = await fixture.api.fetchRecentCollections(author, new AbortController().signal, 1);
    assert.equal(result.status, 'auth');
    assert.equal(signerCalls, 0);
    assert.ok(fixture.sockets.every(socket => socket.closed));
});

test('recent collection discovery caps returned identities and uses no unrelated fallback relay', async () => {
    const now = Math.floor(Date.now() / 1000);
    const fixture = await utilityFixture({
        storedRelays: ['wss://one.example.org'],
        onSend: (socket, frame) => queueMicrotask(() => {
            for (let i = 0; i < 30; i++) socket.receive(['EVENT', frame[1], makeEvent({
                id: i.toString(16).padStart(64, '0'), kind: 30045,
                created_at: now - i, tags: [['d', `directory-${i}`]],
            })]);
            socket.receive(['EOSE', frame[1]]);
        }),
    });
    const result = await fixture.api.fetchRecentCollections(author, new AbortController().signal, now - 1000);
    assert.equal(result.events.length, 20);
    assert.equal(result.events[0].tags[0][1], 'directory-0');
    const empty = await utilityFixture({ storedRelays: [] });
    assert.equal((await empty.api.fetchRecentCollections(author, new AbortController().signal, 1)).status, 'empty');
    assert.equal(empty.sockets.length, 0);
});

test('rejects private relay hints, deduplicates and bounds fanout', async () => {
    const fixture = await utilityFixture({
        decoded: { type: 'nevent', data: { id, relays: [
            'ws://relay:7777', 'wss://localhost', 'wss://localhost.', 'wss://127.0.0.1', 'wss://host.internal.',
            'wss://one.example.com', 'wss://one.example.com/', 'wss://two.example.com', 'wss://three.example.com',
            'wss://four.example.com', 'wss://five.example.com',
        ] } },
        onSend: (socket, frame) => {
            assert.deepEqual(frame[2].ids, [id]);
            queueMicrotask(() => socket.receive(['EOSE', frame[1]]));
        },
    });
    const result = await fixture.api.fetchEvent('ref', new AbortController().signal);
    assert.equal(result.status, 'empty');
    assert.deepEqual(fixture.sockets.map(s => s.url), [
        'wss://one.example.com/', 'wss://two.example.com/', 'wss://three.example.com/', 'wss://four.example.com/',
    ]);
    assert.ok(fixture.sockets.every(s => s.closed));
});

test('exact ID completes immediately when another relay does not respond', async () => {
    const fixture = await utilityFixture({ decoded: { type: 'nevent', data: { id, relays: ['wss://fast.example.org', 'wss://slow.example.org'] } }, onSend: (socket, frame) => {
        if (socket.url.includes('fast.example')) queueMicrotask(() => socket.receive(['EVENT', frame[1], makeEvent()]));
    } });
    const result = await fixture.api.fetchEvent('ref', new AbortController().signal);
    assert.equal(result.status, 'found');
    assert.ok(fixture.sockets.every(socket => socket.closed));
});

test('exact ID ignores mismatched and bad-hash events', async () => {
    const fixture = await utilityFixture({ onSend: (socket, frame) => {
        queueMicrotask(() => {
            socket.receive(['EVENT', frame[1], makeEvent({ id: 'd'.repeat(64) })]);
            socket.receive(['EVENT', frame[1], makeEvent({ hash: 'd'.repeat(64) })]);
            socket.receive(['EVENT', frame[1], makeEvent()]);
        });
    } });
    const result = await fixture.api.fetchEvent('ref', new AbortController().signal);
    assert.equal(result.status, 'found');
    assert.equal(result.event.id, id);
});

test('real nostr-tools rejects tampered hash and invalid signature from relay', async () => {
    let event;
    class Socket {
        constructor() { queueMicrotask(() => this.onopen()); }
        send(raw) {
            const frame = JSON.parse(raw);
            queueMicrotask(() => {
                for (const candidate of [
                    { ...event, content: 'tampered' },
                    { ...event, sig: '0'.repeat(128) },
                    event,
                ]) this.onmessage?.({ data: JSON.stringify(['EVENT', frame[1], candidate]) });
            });
        }
        close() {}
    }
    const context = createContext({
        URL, WebSocket: Socket, AbortController, setTimeout, clearTimeout, console,
        crypto: webcrypto, TextEncoder, TextDecoder, Uint8Array,
    });
    const cache = new Map();
    const vendor = new URL('../../assets/vendor/', import.meta.url);
    async function load(specifier) {
        const path = specifier === 'nostr-tools' ? 'nostr-tools/nostr-tools.index.js'
            : specifier === '@scure/base' ? '@scure/base/base.index.js' : `${specifier}.js`;
        if (!cache.has(path)) cache.set(path, new SourceTextModule(await readFile(new URL(path, vendor), 'utf8'), { context }));
        return cache.get(path);
    }
    const nostr = await load('nostr-tools');
    await nostr.link(specifier => load(specifier));
    await nostr.evaluate();
    const secret = new Uint8Array(32);
    secret[31] = 1;
    event = nostr.namespace.finalizeEvent(runInContext("({ kind: 1, created_at: 10, tags: [], content: 'authentic' })", context), secret);
    const utility = new SourceTextModule(utilitySource, { context });
    await utility.link(specifier => specifier === 'nostr-tools' ? nostr : new SyntheticModule(
        ['getSigner'], function () { this.setExport('getSigner', async () => { throw new Error('none'); }); }, { context },
    ));
    await utility.evaluate();
    const result = await utility.namespace.fetchEvent(nostr.namespace.nip19.noteEncode(event.id), new AbortController().signal);
    assert.equal(result.event.content, 'authentic');
    assert.equal(result.event.sig, event.sig);
});

test('address uses exact d and newest timestamp then lowest id', async () => {
    const fixture = await utilityFixture({
        decoded: { type: 'naddr', data: { kind: 30040, pubkey: author, identifier: ' d: ', relays: [] } },
        onSend: (socket, frame) => queueMicrotask(() => {
            assert.equal(frame[2]['#d'][0], ' d: ');
            socket.receive(['EVENT', frame[1], makeEvent({ kind: 30040, tags: [['d', 'wrong']], created_at: 99 })]);
            socket.receive(['EVENT', frame[1], makeEvent({ kind: 30040, tags: [['d', ' d: ']], id: 'f'.repeat(64), created_at: 20 })]);
            socket.receive(['EVENT', frame[1], makeEvent({ kind: 30040, tags: [['d', ' d: ']], id: 'e'.repeat(64), created_at: 20 })]);
            socket.receive(['EOSE', frame[1]]);
        }),
    });
    const result = await fixture.api.fetchEvent('ref', new AbortController().signal);
    assert.equal(result.event.id, 'e'.repeat(64));
});

test('raw article coordinates preserve empty and long literal identifiers', async () => {
    for (const identifier of ['', `  literal%2F:slug:${'é'.repeat(130)}  `]) {
        const fixture = await utilityFixture({
            onSend: (socket, frame) => queueMicrotask(() => {
                assert.deepEqual(frame[2].kinds, [30023]);
                assert.deepEqual(frame[2].authors, [author]);
                assert.deepEqual(frame[2]['#d'], [identifier]);
                socket.receive(['EVENT', frame[1], makeEvent({ kind: 30023, tags: [['d', identifier]] })]);
                socket.receive(['EOSE', frame[1]]);
            }),
        });
        const result = await fixture.api.fetchEvent(`30023:${author}:${identifier}`, new AbortController().signal);
        assert.equal(result.status, 'found');
        assert.equal(result.event.tags[0][1], identifier);
        assert.equal(fixture.sockets.length, 1);
    }
});

test('locally stored author write relays are used for any addressable kind', async () => {
    const fixture = await utilityFixture({
        decoded: { type: 'naddr', data: { kind: 30817, pubkey: author, identifier: 'citations', relays: ['wss://hint.example.org'] } },
        storedRelays: ['wss://author.example.org', 'wss://author.example.org/', 'ws://insecure.example.org'],
        onSend: (socket, [, sub, filter]) => queueMicrotask(() => {
            assert.deepEqual(filter, { kinds: [30817], authors: [author], '#d': ['citations'], limit: 50 });
            socket.receive(['EOSE', sub]);
        }),
    });
    assert.equal((await fixture.api.fetchEvent('ref', new AbortController().signal)).status, 'empty');
    assert.deepEqual(fixture.sockets.map(s => s.url), ['wss://author.example.org/', 'wss://hint.example.org/']);
});

test('an exact event ID uses the supplied author without weakening the ID filter', async () => {
    const fixture = await utilityFixture({ storedRelays: ['wss://author.example.org'],
        onSend: (socket, [, sub, filter]) => queueMicrotask(() => {
            assert.deepEqual(filter, { ids: [id], limit: 1 });
            socket.receive(['EVENT', sub, makeEvent()]);
        }),
    });
    const result = await fixture.api.fetchEvent('ref', new AbortController().signal, author);
    assert.equal(result.status, 'found');
    assert.deepEqual(fixture.sockets.map(s => s.url), ['wss://author.example.org/']);
});

test('a missing local relay list is discovered on profiles.nostr1.com', async () => {
    const identifier = ' Article:with spaces ';
    const fixture = await utilityFixture({
        decoded: { type: 'naddr', data: { kind: 30023, pubkey: author, identifier, relays: [] } },
        storedRelays: null,
        onSend: (socket, [, sub, filter]) => queueMicrotask(() => {
            if (filter.kinds[0] === 10002) {
                assert.deepEqual(filter, { kinds: [10002], authors: [author], limit: 1 });
                const list = makeEvent({ kind: 10002, tags: [['r', 'wss://stale.example.org']] });
                for (const bad of [{ valid: false }, { hash: '0'.repeat(64) }, { pubkey: id }, { kind: 1 }]) {
                    socket.receive(['EVENT', sub, { ...list, created_at: 20, ...bad }]);
                }
                socket.receive(['EVENT', sub, list]);
                if (socket.url.includes('profiles.nostr1.com')) {
                    socket.receive(['EVENT', sub, { ...list, created_at: 11, tags: [
                        ['r', 'wss://author.example.org', 'write'], ['r', 'wss://both.example.org'],
                    ] }]);
                }
            } else {
                assert.deepEqual(filter, { kinds: [30023], authors: [author], '#d': [identifier], limit: 50 });
                const article = makeEvent({ kind: 30023, tags: [['d', identifier]] });
                socket.receive(['EVENT', sub, { ...article, created_at: 21, tags: [['d', identifier.trim()]] }]);
                if (socket.url.includes('author.example')) socket.receive(['EVENT', sub, article]);
            }
            socket.receive(['EOSE', sub]);
        }),
    });
    const result = await fixture.api.fetchEvent('ref', new AbortController().signal);
    assert.equal(result.status, 'found');
    assert.equal(result.event.kind, 30023);
    assert.equal(result.event.tags[0][1], identifier);
    assert.deepEqual(fixture.sockets.map(s => s.url), [
        'wss://profiles.nostr1.com/', 'wss://author.example.org/', 'wss://both.example.org/',
    ]);
    assert.ok(fixture.sockets.every(s => s.closed));
});

test('discovered relay lists skip read-only, unsafe and duplicate relays and respect the cap', async () => {
    const fixture = await utilityFixture({
        decoded: { type: 'naddr', data: { kind: 30023, pubkey: author, identifier: 'abc', relays: ['wss://hint.example.org'] } },
        storedRelays: null,
        onSend: (socket, [, sub, filter]) => queueMicrotask(() => {
            if (filter.kinds[0] === 10002) {
                socket.receive(['EVENT', sub, makeEvent({ kind: 10002, tags: [
                    ['r', 'wss://hint.example.org/'], ['r', 'wss://127.0.0.1'],
                    ['r', 'ws://insecure.example.org'], ['r', 'wss://read.example.org', 'read'],
                    ['r', 'wss://unknown.example.org', 'other'], ['p', 'wss://other.example.org'],
                    ['r', 'wss://one.example.org'], ['r', 'wss://ONE.example.org/', 'write'],
                    ['r', 'wss://two.example.org'], ['r', 'wss://three.example.org'],
                    ['r', 'wss://four.example.org'], ['r', 'wss://five.example.org'],
                ] })]);
            }
            socket.receive(['EOSE', sub]);
        }),
    });
    const result = await fixture.api.fetchEvent('ref', new AbortController().signal);
    assert.equal(result.status, 'empty');
    assert.deepEqual(fixture.sockets.map(s => s.url), [
        'wss://profiles.nostr1.com/', 'wss://hint.example.org/',
        'wss://one.example.org/', 'wss://two.example.org/', 'wss://three.example.org/',
    ]);
});

test('discovery works for all author-scoped addresses and never returns relay metadata as content', async () => {
    for (const [ref, count] of [['ref', 1], [`30024:${author}:draft`, 2], [`30023:${author}:article`, 2]]) {
        const fixture = await utilityFixture({ storedRelays: null, onSend: (socket, [, sub, filter]) => queueMicrotask(() => {
            if (filter.kinds?.[0] === 10002) {
                socket.receive(['EVENT', sub, makeEvent({ kind: 10002, tags: [['r', 'wss://reader.example.org', 'read']] })]);
            }
            socket.receive(['EOSE', sub]);
        }) });
        const result = await fixture.api.fetchEvent(ref, new AbortController().signal);
        assert.equal(result.status, 'empty');
        assert.equal(result.event, undefined);
        assert.equal(fixture.sockets.length, count);
    }
});

test('cancellation and timeouts during NIP-65 discovery close sockets and preserve the result status', async () => {
    for (const status of ['aborted', 'failed']) {
        const abort = new AbortController();
        const timers = fakeTimers();
        const fixture = await utilityFixture({ timers, storedRelays: null, onSend: (socket, [, sub, filter]) => {
            if (filter.kinds[0] === 30023) queueMicrotask(() => socket.receive(['EOSE', sub]));
        } });
        const pending = fixture.api.fetchEvent(`30023:${author}:article`, abort.signal);
        await new Promise(resolve => setImmediate(resolve));
        assert.equal(fixture.sockets.length, 1);
        if (status === 'aborted') abort.abort();
        else timers.advance(15000);
        if (status === 'failed') {
            await new Promise(resolve => setImmediate(resolve));
            timers.advance(15000);
        }
        assert.equal((await pending).status, status);
        assert.ok(fixture.sockets.every(s => s.closed));
    }
});

test('discovery shares the two-prompt AUTH budget with the target lookup', async () => {
    let prompts = 0;
    const fixture = await utilityFixture({
        storedRelays: null,
        signer: { getPublicKey: async () => { prompts++; throw new Error('Declined'); } },
        onSend: (socket, [, sub, filter]) => queueMicrotask(() => {
            if (filter.kinds[0] === 10002) {
                socket.receive(['EVENT', sub, makeEvent({ kind: 10002, tags: [['r', 'wss://author.example.org'], ['r', 'wss://second.example.org']] })]);
                socket.receive(['EOSE', sub]);
            } else {
                socket.receive(['AUTH', 'challenge']);
                socket.receive(['CLOSED', sub, 'auth-required: sign in']);
            }
        }),
    });
    assert.equal((await fixture.api.fetchEvent(`30023:${author}:article`, new AbortController().signal)).status, 'auth');
    assert.equal(fixture.sockets.length, 3);
    assert.equal(prompts, 2);
});

test('AUTH is relay-bound and validates signer identity, and no signer is visible', async () => {
    let signedTags;
    const signer = {
        getPublicKey: async () => author,
        signEvent: async event => {
            signedTags = event.tags;
            return makeEvent({ ...event, pubkey: author });
        },
    };
    const fixture = await utilityFixture({ signer, onSend: (socket, frame) => {
        if (frame[0] === 'REQ' && !socket.authenticated) {
            queueMicrotask(() => {
                socket.receive(['CLOSED', frame[1], 'auth-required: sign in']);
                socket.receive(['AUTH', 'challenge']);
            });
        } else if (frame[0] === 'AUTH') {
            assert.equal(frame[1].tags[0][1], socket.url);
            socket.authenticated = true;
            queueMicrotask(() => socket.receive(['OK', frame[1].id, true, '']));
        } else {
            queueMicrotask(() => socket.receive(['EOSE', frame[1]]));
        }
    } });
    assert.equal((await fixture.api.fetchEvent('ref', new AbortController().signal)).status, 'empty');
    assert.equal(signedTags[1][1], 'challenge');
    const requestAuth = socket => queueMicrotask(() => {
        socket.receive(['AUTH', 'challenge']);
        socket.receive(['CLOSED', 'browser-event', 'auth-required: sign in']);
    });
    const noSigner = await utilityFixture({ onSend: requestAuth });
    assert.equal((await noSigner.api.fetchEvent('ref', new AbortController().signal)).status, 'auth');
    const badSigner = await utilityFixture({ signer: { ...signer, getPublicKey: async () => 'f'.repeat(64) },
        onSend: requestAuth });
    assert.equal((await badSigner.api.fetchEvent('ref', new AbortController().signal)).status, 'auth');
});

test('disconnect aborts sockets and transport failure is not an empty result', async () => {
    const fixture = await utilityFixture();
    const abort = new AbortController();
    const pending = fixture.api.fetchEvent('ref', abort.signal);
    abort.abort();
    assert.equal((await pending).status, 'aborted');
    assert.ok(fixture.sockets.every(s => s.closed));
    const failed = await utilityFixture({ onSend: socket => queueMicrotask(() => socket.onerror()) });
    assert.equal((await failed.api.fetchEvent('ref', new AbortController().signal)).status, 'failed');
});

test('unsolicited AUTH does not prompt on successful public reads', async () => {
    let prompts = 0;
    const fixture = await utilityFixture({
        signer: { getPublicKey: async () => { prompts++; return author; } },
        onSend: (socket, frame) => queueMicrotask(() => {
            socket.receive(['AUTH', 'proactive']);
            socket.receive(['EOSE', frame[1]]);
        }),
    });
    assert.equal((await fixture.api.fetchEvent('ref', new AbortController().signal)).status, 'empty');
    assert.equal(prompts, 0);
});

test('rotated challenges are signed again and stale auth acknowledgements ignored', async () => {
    let signed = 0;
    const signer = {
        getPublicKey: async () => author,
        signEvent: async event => makeEvent({ ...event, id: (++signed === 1 ? 'd' : 'e').repeat(64) }),
    };
    const fixture = await utilityFixture({
        decoded: { type: 'nevent', data: { id, relays: ['wss://one.example.com', 'wss://two.example.com'] } },
        signer,
        onSend: (socket, frame) => {
            if (socket.url !== 'wss://one.example.com/') {
                if (frame[0] === 'REQ') queueMicrotask(() => socket.receive(['EOSE', frame[1]]));
            } else if (frame[0] === 'REQ' && !socket.authenticated) {
                queueMicrotask(() => {
                    socket.receive(['AUTH', 'first']);
                    socket.receive(['CLOSED', frame[1], 'auth-required: sign in']);
                });
            } else if (frame[0] === 'AUTH' && frame[1].tags[1][1] === 'first') {
                queueMicrotask(() => {
                    socket.receive(['AUTH', 'second']);
                    socket.receive(['OK', frame[1].id, true]);
                });
            } else if (frame[0] === 'AUTH') {
                assert.equal(frame[1].tags[1][1], 'second');
                socket.authenticated = true;
                queueMicrotask(() => socket.receive(['OK', frame[1].id, true]));
            } else {
                queueMicrotask(() => socket.receive(['EOSE', frame[1]]));
            }
        },
    });
    assert.equal((await fixture.api.fetchEvent('ref', new AbortController().signal)).status, 'empty');
    assert.equal(signed, 2);
});

test('aborting while obtaining signer prevents a signing prompt', async () => {
    let resolveKey, signed = 0;
    const fixture = await utilityFixture({
        signer: {
            getPublicKey: () => new Promise(resolve => { resolveKey = resolve; }),
            signEvent: async () => { signed++; },
        },
        onSend: socket => queueMicrotask(() => {
            socket.receive(['CLOSED', 'browser-event', 'auth-required: sign in']);
            socket.receive(['AUTH', 'challenge']);
        }),
    });
    const abort = new AbortController();
    const pending = fixture.api.fetchEvent('ref', abort.signal);
    await new Promise(resolve => setImmediate(resolve));
    abort.abort();
    resolveKey(author);
    assert.equal((await pending).status, 'aborted');
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(signed, 0);
});

function fakeTimers() {
    let now = 0, next = 0;
    const pending = new Map();
    return {
        setTimeout(callback, delay) {
            const key = ++next;
            pending.set(key, { callback, at: now + delay });
            return key;
        },
        clearTimeout(key) { pending.delete(key); },
        advance(ms) {
            now += ms;
            for (const [key, timer] of [...pending]) {
                if (timer.at <= now) {
                    pending.delete(key);
                    timer.callback();
                }
            }
        },
    };
}

test('slow remote signer approval gets its own deadline and authenticated reads get a fresh timeout', async () => {
    const timers = fakeTimers();
    let approve, authenticatedSocket;
    const fixture = await utilityFixture({
        timers,
        signer: {
            getPublicKey: async () => author,
            signEvent: event => new Promise(resolve => { approve = () => resolve(makeEvent(event)); }),
        },
        onSend: (socket, frame) => {
            if (!socket.url.includes('decentnewsroom')) {
                queueMicrotask(() => socket.receive(['EOSE', frame[1]]));
            } else if (frame[0] === 'AUTH') {
                authenticatedSocket = socket;
                queueMicrotask(() => socket.receive(['OK', frame[1].id, true]));
            } else if (!authenticatedSocket) {
                queueMicrotask(() => {
                    socket.receive(['AUTH', 'challenge']);
                    socket.receive(['CLOSED', frame[1], 'auth-required: sign in']);
                });
            }
        },
    });
    const pending = fixture.api.fetchEvent('ref', new AbortController().signal);
    await new Promise(resolve => setImmediate(resolve));
    timers.advance(90000);
    assert.equal(fixture.sockets[0].closed, undefined);
    approve();
    await new Promise(resolve => setImmediate(resolve));
    timers.advance(14999);
    assert.equal(authenticatedSocket.closed, undefined);
    authenticatedSocket.receive(['EVENT', 'browser-event', makeEvent()]);
    assert.equal((await pending).status, 'found');
    assert.ok(fixture.sockets.every(socket => socket.closed));
});

test('AUTH deadline is bounded despite repeated challenges and late signer results are ignored', async () => {
    const timers = fakeTimers();
    let resolveKey, signed = 0;
    const fixture = await utilityFixture({
        timers,
        signer: {
            getPublicKey: () => new Promise(resolve => { resolveKey = resolve; }),
            signEvent: async () => { signed++; },
        },
        onSend: (socket, frame) => queueMicrotask(() => {
            socket.receive(['AUTH', 'challenge']);
            socket.receive(['CLOSED', frame[1], 'auth-required: sign in']);
        }),
    });
    const pending = fixture.api.fetchEvent('ref', new AbortController().signal);
    await new Promise(resolve => setImmediate(resolve));
    timers.advance(119999);
    assert.ok(fixture.sockets.every(socket => !socket.closed));
    for (const socket of fixture.sockets) {
        socket.receive(['AUTH', 'rotated']);
        socket.receive(['CLOSED', 'browser-event', 'auth-required: sign in']);
    }
    timers.advance(1);
    assert.equal((await pending).status, 'auth');
    resolveKey(author);
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(signed, 0);
    assert.ok(fixture.sockets.every(socket => socket.closed));
});

test('ordinary reads time out after fifteen seconds', async () => {
    const timers = fakeTimers();
    const fixture = await utilityFixture({ timers });
    const pending = fixture.api.fetchEvent('ref', new AbortController().signal);
    await new Promise(resolve => setImmediate(resolve));
    timers.advance(14999);
    assert.ok(fixture.sockets.every(socket => !socket.closed));
    timers.advance(1);
    assert.equal((await pending).status, 'failed');
    assert.ok(fixture.sockets.every(socket => socket.closed));
});

async function controllerFixture(fetchEventImpl, upload) {
    const createElement = tag => ({
        tag, children: [],
        get textContent() { return this.children.map(node => typeof node === 'string' ? node : node.textContent).join(''); },
        set textContent(value) { this.children = [value]; },
        get childElementCount() { return this.children.filter(node => typeof node !== 'string').length; },
        setAttribute(name, value) { this[name] = value; },
        addEventListener(name, callback) { this['on' + name] = callback; },
        append(...nodes) { this.children.push(...nodes); },
        replaceChildren(...nodes) { this.children = nodes; },
    });
    const warnings = [];
    const context = createContext({
        AbortController, URL, document: { createElement }, fetch: upload,
        console: { warn: (...args) => warnings.push(args) },
    });
    const module = new SourceTextModule(controllerSource, { context });
    await module.link(specifier => {
        const exports = specifier === '@hotwired/stimulus' ? { Controller: class {} }
            : specifier === 'nostr-tools' ? { nip19: { noteEncode: id => 'note1' + id, npubEncode: pubkey => 'npub1' + pubkey } }
            : {
                fetchEvent: fetchEventImpl,
                decodeTarget: () => ({ kind: 30041, pubkey: author, identifier: 'chapter' }),
                matchesTarget: (event, target) => event.kind === target.kind && event.pubkey === target.pubkey
                    && event.tags.find(tag => tag[0] === 'd')?.[1] === target.identifier,
            };
        return new SyntheticModule(Object.keys(exports), function () {
            for (const [key, value] of Object.entries(exports)) this.setExport(key, value);
        }, { context });
    });
    await module.evaluate();
    const controller = new module.namespace.default();
    Object.assign(controller, {
        identifierValue: 'ref', tokenValue: 'token', kindsValue: [1],
        labelsValue: { warning: 'reveal', loading: 'loading', failed: 'failed', details: 'Details' },
        buttonTarget: {}, statusTarget: createElement('status'), resultTarget: createElement('result'),
    });
    return { controller, warnings };
}

test('Bookshelf replaces a saved event with its formatted reader fragment', async () => {
    const calls = [];
    const { controller } = await controllerFixture(async () => {}, async (url) => {
        calls.push(url);
        return url === '/api/events/enrich'
            ? Response.json({ results: [{ status: 'saved' }] })
            : new Response('<header>Author</header><h1>Citations</h1>', { headers: { 'Content-Type': 'text/html; charset=UTF-8' } });
    });
    Object.assign(controller, { automaticValue: true, hasContentUrlValue: true, contentUrlValue: '/bookshelf/entry' });
    assert.equal(await controller.enrich(makeEvent({ kind: 30817 }), new AbortController()), true);
    assert.deepEqual(calls, ['/api/events/enrich', '/bookshelf/entry']);
    assert.equal(controller.resultTarget.innerHTML, '<header>Author</header><h1>Citations</h1>');
});

test('Bookshelf does not display an unsuccessful reader fragment', async () => {
    const { controller } = await controllerFixture(async () => {}, async url => url === '/api/events/enrich'
        ? Response.json({ results: [{ status: 'saved' }] })
        : new Response('unavailable', { status: 404 }));
    Object.assign(controller, { automaticValue: true, hasContentUrlValue: true, contentUrlValue: '/bookshelf/entry' });
    assert.equal(await controller.enrich(makeEvent({ kind: 30817 }), new AbortController()), false);
    assert.equal(controller.resultTarget.innerHTML, undefined);
});

test('Reading Nook waits for a click, authorizes the occurrence locally, then fetches and enriches in the browser', async () => {
    const calls = [];
    const event = makeEvent({ kind: 30041, tags: [['d', 'chapter']] });
    const fixture = await controllerFixture(async (identifier, _signal, pubkey) => {
        calls.push(['relay', identifier, pubkey]);
        return { status: 'found', event };
    }, async (url, options) => {
        calls.push([url, options]);
        return { ok: true, json: async () => url === '/nook?prepare=1'
            ? { status: 'fetchable', identifier: 'pinned-note', coordinateIdentifier: 'chapter-naddr' }
            : { results: [{ status: 'saved' }] } };
    });
    Object.assign(fixture.controller, { hasPrepareUrlValue: true, prepareUrlValue: '/nook?prepare=1', kindsValue: [30041] });
    assert.equal(calls.length, 0);
    await fixture.controller.fetch();
    assert.deepEqual(calls.map(call => call[0]), ['/nook?prepare=1', 'relay', '/api/events/enrich']);
    assert.equal(calls[0][1].cache, 'no-store');
    assert.equal(calls[1][1], 'pinned-note');
    assert.equal(calls[1][2], author);
    assert.equal(fixture.controller.statusTarget.textContent, '');
});

test('Reading Nook denied preparation never connects to relays or uploads', async () => {
    let relayCalls = 0;
    const fixture = await controllerFixture(async () => { relayCalls++; }, async () => ({
        ok: false, status: 404,
    }));
    Object.assign(fixture.controller, { hasPrepareUrlValue: true, prepareUrlValue: '/nook' });
    await fixture.controller.fetch();
    assert.equal(relayCalls, 0);
    assert.equal(fixture.controller.resultTarget.children.length, 0);
});

test('disconnect during Reading Nook preparation prevents relay lookup', async () => {
    let resolvePreparation, relayCalls = 0;
    const fixture = await controllerFixture(async () => { relayCalls++; }, () => new Promise(resolve => {
        resolvePreparation = resolve;
    }));
    Object.assign(fixture.controller, { hasPrepareUrlValue: true, prepareUrlValue: '/nook' });
    const pending = fixture.controller.fetch();
    fixture.controller.disconnect();
    resolvePreparation({ ok: true, json: async () => ({
        status: 'fetchable', identifier: 'pin', coordinateIdentifier: 'naddr',
    }) });
    await pending;
    assert.equal(relayCalls, 0);
});

test('Reading Nook rejects an exact pin with a mismatched coordinate before preview or enrichment', async () => {
    let uploads = 0;
    const fixture = await controllerFixture(async () => ({ status: 'found', event: makeEvent() }), async () => {
        uploads++;
        return { ok: true, json: async () => ({ status: 'fetchable', identifier: 'pin', coordinateIdentifier: 'naddr' }) };
    });
    Object.assign(fixture.controller, { hasPrepareUrlValue: true, prepareUrlValue: '/nook' });
    await fixture.controller.fetch();
    assert.equal(uploads, 1);
    assert.equal(fixture.controller.resultTarget.children.length, 0);
});

test('safe preview appears before upload completes and survives upload failure', async () => {
    let rejectUpload, request;
    const event = makeEvent({ content: '<img src=x onerror=alert(1)>', tags: [['title', '<b>title</b>']] });
    const fixture = await controllerFixture(async () => ({ status: 'found', event }), (url, options) => {
        request = { url, options };
        return new Promise((_resolve, reject) => { rejectUpload = reject; });
    });
    await fixture.controller.fetch();
    const root = fixture.controller.resultTarget.children[0];
    assert.equal(root.children[1].textContent, '<b>title</b>');
    assert.equal(root.children[2].textContent, event.content);
    assert.equal(fixture.controller.statusTarget.textContent, '');
    assert.equal(request.url, '/api/events/enrich');
    assert.equal(request.options.headers['X-CSRF-TOKEN'], 'token');
    rejectUpload(new Error('offline'));
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(fixture.controller.resultTarget.children[0], root);
    assert.equal(fixture.controller.statusTarget.textContent, '');
    assert.equal(fixture.warnings.length, 1);
});

test('an embedded fetch prompt stays available after a miss and disappears when its retry renders the event', async () => {
    let result = { status: 'empty' };
    const { controller } = await controllerFixture(async () => result, async () => ({
        ok: true, json: async () => ({ results: [{ status: 'saved' }] }),
    }));
    controller.hasPromptTarget = true;
    controller.promptTarget = { hidden: false };
    await controller.fetch();
    assert.equal(controller.promptTarget.hidden, false);
    assert.equal(controller.buttonTarget.disabled, false);
    assert.equal(controller.resultTarget.children.length, 0);

    result = { status: 'found', event: makeEvent() };
    await controller.fetch();
    assert.equal(controller.promptTarget.hidden, true);
    assert.equal(controller.resultTarget.children[0].tag, 'article');
});

test('kind 1 renders each signed image inline once and appends tag-only images as images', async () => {
    const inline = 'https://photos.example/file?size=large';
    const attached = 'http://photos.example/extra.jpeg';
    const event = makeEvent({
        content: `Before ${inline}, after\n${inline} https://photos.example/elsewhere`,
        tags: [
            ['imeta', 'url ' + attached], ['imeta', 'm image/jpeg', 'alt Photo description', 'url ' + inline],
            ['imeta', 'url ' + attached], ['imeta', 'url javascript:alert(1)', 'm image/png'],
            ['imeta', 'url https://photos.example/not-an-image.jpg', 'm video/mp4'],
        ],
    });
    const { controller } = await controllerFixture(async () => ({ status: 'found', event }), () => new Promise(() => {}));
    await controller.fetch();
    const card = controller.resultTarget.children[0];
    const body = card.children.at(-1);
    assert.equal(card.className, 'fetched-event');
    assert.equal(body.textContent, 'Before , after\n https://photos.example/elsewhere');
    const images = body.children.filter(node => node.tag === 'img');
    assert.deepEqual(images.map(image => image.src), [inline, attached]);
    assert.equal(body.children[1], images[0]);
    assert.equal(images[0].alt, 'Photo description');
    assert.ok(!card.textContent.includes(event.id));
});

test('duplicate cards recheck locally on click and only the eligible miss queries relays and enriches', async () => {
    const identifier = 'nevent1reference';
    const localHtml = '<article>Stored note</article>';
    let stored = false;
    const calls = [];
    async function request(url, options) {
        calls.push(url);
        if (url === '/api/events/enrich') {
            stored = true;
            return Response.json({ results: [{ status: 'saved' }] });
        }
        assert.equal(options.cache, 'no-store');
        assert.equal(options.credentials, 'same-origin');
        const target = JSON.parse(options.body).identifier;
        const type = target === identifier ? 'nevent' : 'note';
        assert.ok(target === identifier || target === 'note1' + id);
        assert.deepEqual(JSON.parse(options.body), {
            identifier: target, type, decoded: { bech: target, type }, inlineFetch: true,
        });
        return stored ? new Response(localHtml, { headers: { 'Content-Type': 'text/html; charset=UTF-8' } })
            : Response.json({ status: 'fetchable', identifier });
    }
    async function lookup(ref) {
        assert.equal(ref, identifier);
        calls.push('relay');
        return { status: 'found', event: makeEvent() };
    }
    const cards = [];
    for (let i = 0; i < 2; i++) {
        const { controller } = await controllerFixture(lookup, request);
        Object.assign(controller, { identifierValue: identifier, checkLocalValue: true, hasPromptTarget: true, promptTarget: {} });
        cards.push(controller);
    }
    assert.deepEqual(calls, []);
    await cards[0].fetch();
    assert.equal(cards[0].resultTarget.children[0].tag, 'article');
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(cards[0].resultTarget.innerHTML, localHtml);
    await cards[1].fetch();
    assert.equal(cards[1].resultTarget.innerHTML, localHtml);
    assert.equal(cards[1].promptTarget.hidden, true);
    assert.equal(cards[1].statusTarget.textContent, '');
    assert.deepEqual(calls, ['/api/preview/', 'relay', '/api/events/enrich', '/api/preview/', '/api/preview/']);
});

test('failed or mismatched local checks leave the prompt available without querying relays', async () => {
    const identifier = 'note1reference';
    for (const response of [
        Response.json({ status: 'fetchable', identifier: 'note1other' }),
        Response.json({ status: 'unavailable', identifier }),
        new Response(' ', { headers: { 'Content-Type': 'text/html' } }),
        new Response('<div>Unexpected format</div>'),
        new Response(null, { status: 503 }),
    ]) {
        let relayCalls = 0;
        const { controller } = await controllerFixture(async () => { relayCalls++; }, async () => response);
        Object.assign(controller, { identifierValue: identifier, checkLocalValue: true, hasPromptTarget: true, promptTarget: { hidden: false } });
        await controller.fetch();
        assert.equal(relayCalls, 0);
        assert.equal(controller.promptTarget.hidden, false);
        assert.equal(controller.buttonTarget.disabled, false);
    }
});

test('disconnect cancels a pending local check and discards its late preview', async () => {
    let resolvePreview, signal, relayCalls = 0;
    const { controller } = await controllerFixture(async () => { relayCalls++; }, (_url, options) => {
        signal = options.signal;
        return new Promise(resolve => { resolvePreview = resolve; });
    });
    Object.assign(controller, { checkLocalValue: true, identifierValue: 'naddr1reference' });
    const pending = controller.fetch();
    controller.disconnect();
    resolvePreview(new Response('<article>Stored locally</article>', { headers: { 'Content-Type': 'text/html' } }));
    await pending;
    assert.equal(signal.aborted, true);
    assert.equal(relayCalls, 0);
    assert.equal(controller.resultTarget.innerHTML, undefined);
});

test('sensitive evidence defers title, text and image creation until reveal without changing upload', async () => {
    for (const tag of [['content-warning'], ['L', 'NSFW'], ['l', 'x', 'CONTENT-WARNING'], ['t', 'Adult']]) {
        const url = 'https://photos.example/p.png';
        const event = makeEvent({ tags: [tag, ['title', '<unsafe>'], ['imeta', 'url ' + url]], content: '<script>unsafe</script>' });
        let payload;
        const fixture = await controllerFixture(async () => ({ status: 'found', event }), (url, options) => {
            if (url === '/api/preview/') return new Promise(() => {});
            payload = JSON.parse(options.body);
            return Promise.resolve({ ok: true, json: async () => ({ results: [{ status: 'saved' }] }) });
        });
        await fixture.controller.fetch();
        const disclosure = fixture.controller.resultTarget.children[0];
        assert.equal(disclosure.tag, 'details');
        assert.equal(disclosure.children[0].textContent, 'reveal');
        assert.equal(disclosure.children.length, 1);
        disclosure.open = true;
        disclosure.ontoggle();
        assert.equal(disclosure.children[1].children[1].textContent, '<unsafe>');
        assert.equal(disclosure.children[1].children[2].textContent, event.content);
        assert.equal(disclosure.children[1].children[2].children.at(-1).src, url);
        assert.deepEqual(payload.events[0].tags, event.tags);
    }
});

test('disconnect suppresses stale updates and aborts uploads', async () => {
    let resolveFetch;
    const fixture = await controllerFixture(() => new Promise(resolve => { resolveFetch = resolve; }), () => new Promise(() => {}));
    const pending = fixture.controller.fetch();
    fixture.controller.disconnect();
    resolveFetch({ status: 'found', event: makeEvent() });
    await pending;
    assert.equal(fixture.controller.resultTarget.children.length, 0);

    let uploadSignal;
    const second = await controllerFixture(async () => ({ status: 'found', event: makeEvent() }),
        (_url, options) => { uploadSignal = options.signal; return new Promise(() => {}); });
    await second.controller.fetch();
    second.controller.disconnect();
    assert.equal(uploadSignal.aborted, true);
});

test('unsupported index kinds remain readable without an enrichment request', async () => {
    let uploads = 0;
    const fixture = await controllerFixture(async () => ({ status: 'found', event: makeEvent({ kind: 22242, content: '' }) }),
        () => { uploads++; });
    await fixture.controller.fetch();
    assert.equal(fixture.controller.statusTarget.textContent, '');
    assert.equal(uploads, 0);
    const details = fixture.controller.resultTarget.children[0].children.at(-1).children.at(-1);
    assert.equal(details.href, '/e/note1' + id);
    assert.equal(details.textContent, 'Details');
});

test('protected articles are previewed without uploading them', async () => {
    let uploads = 0;
    const event = makeEvent({ kind: 30023, tags: [['d', 'story'], ['-']] });
    const fixture = await controllerFixture(async () => ({ status: 'found', event }), () => { uploads++; });
    fixture.controller.kindsValue = [30023];

    await fixture.controller.fetch();

    assert.equal(fixture.controller.statusTarget.textContent, '');
    assert.equal(uploads, 0);
});

test('failed or still-missing local refresh preserves the immediate note and never fetches relays again', async () => {
    for (const refresh of [
        Response.json({ status: 'fetchable', identifier: 'note1' + id }), new Response(null, { status: 503 }),
    ]) {
        let relayCalls = 0, refreshCalls = 0;
        const { controller } = await controllerFixture(async () => { relayCalls++; return { status: 'found', event: makeEvent() }; },
            async url => {
                if (url === '/api/events/enrich') return Response.json({ results: [{ status: 'duplicate' }] });
                refreshCalls++;
                return refresh;
            });
        await controller.fetch();
        await new Promise(resolve => setImmediate(resolve));
        assert.equal(relayCalls, 1);
        assert.equal(refreshCalls, 1);
        assert.equal(controller.resultTarget.innerHTML, undefined);
        assert.equal(controller.resultTarget.children[0].children.at(-1).textContent, 'hello');
    }
});

test('a late local refresh cannot replace a newer lookup in the same occurrence', async () => {
    let resolveRefresh, lookups = 0;
    const { controller } = await controllerFixture(async () => ({
        status: 'found', event: ++lookups === 1 ? makeEvent() : makeEvent({ kind: 22242, content: 'newer' }),
    }), async url => url === '/api/events/enrich' ? Response.json({ results: [{ status: 'saved' }] })
        : new Promise(resolve => { resolveRefresh = resolve; }));
    await controller.fetch();
    await new Promise(resolve => setImmediate(resolve));
    await controller.fetch();
    resolveRefresh(new Response('<p>Old result</p>', { headers: { 'Content-Type': 'text/html' } }));
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(controller.resultTarget.innerHTML, undefined);
    assert.equal(controller.resultTarget.children[0].children.at(-1).textContent, 'newer');
});

test('an authorized warning keeps the signed disclosure available while a policy denial replaces it', async () => {
    const event = makeEvent({ tags: [['content-warning']] });
    for (const sensitive of [true, false]) {
        const headers = { 'Content-Type': 'text/html' };
        if (sensitive) headers['X-Preview-Status'] = 'sensitive';
        const { controller } = await controllerFixture(async () => ({ status: 'found', event }),
            async url => url === '/api/events/enrich' ? Response.json({ results: [{ status: 'saved' }] })
                : new Response('<p>Warning or denial</p>', { headers }));
        await controller.fetch();
        await new Promise(resolve => setImmediate(resolve));
        if (sensitive) {
            assert.equal(controller.resultTarget.innerHTML, undefined);
            assert.equal(controller.resultTarget.children[0].tag, 'details');
        } else {
            assert.equal(controller.resultTarget.innerHTML, '<p>Warning or denial</p>');
        }
    }
});

test('per-event indexing failures are warned without changing the displayed event', async () => {
    for (const result of [
        { status: 'invalid' }, { status: 'not_stored' }, { status: 'failed' },
        { status: 'saved', article: 'failed' }, { status: 'duplicate', graph: 'failed' },
    ]) {
        const fixture = await controllerFixture(async () => ({ status: 'found', event: makeEvent() }),
            async () => ({ ok: true, json: async () => ({ results: [result] }) }));
        await fixture.controller.fetch();
        await new Promise(resolve => setImmediate(resolve));
        assert.equal(fixture.warnings.length, 1, JSON.stringify(result));
        assert.equal(fixture.controller.statusTarget.textContent, '');
        assert.equal(fixture.controller.resultTarget.children[0].children[1].textContent, 'hello');
    }
    for (const status of ['saved', 'duplicate', 'suppressed', 'unsupported']) {
        const fixture = await controllerFixture(async () => ({ status: 'found', event: makeEvent() }),
            async url => url === '/api/events/enrich' ? Response.json({ results: [{ status }] })
                : new Response('<article>Stored note</article>', { headers: { 'Content-Type': 'text/html' } }));
        await fixture.controller.fetch();
        await new Promise(resolve => setImmediate(resolve));
        assert.equal(fixture.warnings.length, 0, status);
    }
});
