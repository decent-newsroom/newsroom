import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { SourceTextModule, SyntheticModule, createContext } from 'node:vm';
import test from 'node:test';

const source = await readFile(new URL('../../assets/controllers/content/recent_collections_controller.js', import.meta.url), 'utf8');

async function fixture(discover, upload) {
    const calls = [];
    const context = createContext({
        AbortController, TextEncoder, Date, setTimeout, clearTimeout, console,
        sessionStorage: { getItem: () => null, setItem: () => {} },
        fetch: async (url, options) => { calls.push({ url, options }); return upload(url, options); },
        window: { location: { reload() {} } },
    });
    const module = new SourceTextModule(source, { context });
    await module.link(specifier => specifier === '@hotwired/stimulus'
        ? new SyntheticModule(['Controller'], function () { this.setExport('Controller', class {}); }, { context })
        : new SyntheticModule(['fetchRecentCollections'], function () { this.setExport('fetchRecentCollections', discover); }, { context }));
    await module.evaluate();
    const controller = new module.namespace.default();
    controller.pubkeyValue = 'a'.repeat(64);
    controller.tokenValue = 'token';
    controller.noticeTarget = { hidden: true };
    controller.operation = new AbortController();
    return { controller, calls };
}

test('uploads the verified batch with CSRF and shows a notice only for newly saved events', async () => {
    const event = { id: 'b'.repeat(64), kind: 30045 };
    const f = await fixture(async () => ({ status: 'found', events: [event] }), async () => ({
        ok: true, redirected: false, json: async () => ({ results: [{ status: 'saved' }] }),
    }));
    await f.controller.discover(f.controller.operation);
    assert.equal(f.calls.length, 1);
    assert.equal(f.calls[0].url, '/api/events/enrich');
    assert.equal(f.calls[0].options.headers['X-CSRF-TOKEN'], 'token');
    assert.deepEqual(JSON.parse(f.calls[0].options.body), { events: [event] });
    assert.equal(f.controller.noticeTarget.hidden, false);
});

test('a duplicate or an aborted lookup does not show a refresh notice', async () => {
    const f = await fixture(async () => ({ status: 'found', events: [{ id: 'b' }] }), async () => ({
        ok: true, redirected: false, json: async () => ({ results: [{ status: 'duplicate' }] }),
    }));
    await f.controller.discover(f.controller.operation);
    assert.equal(f.controller.noticeTarget.hidden, true);
    f.controller.operation.abort();
    await f.controller.discover(f.controller.operation);
    assert.equal(f.calls.length, 1);
});

test('oversized events are skipped without sending an over-limit upload', async () => {
    const f = await fixture(async () => ({ status: 'found', events: [{ content: 'x'.repeat(960000) }] }), async () => {
        throw new Error('unexpected upload');
    });
    await f.controller.discover(f.controller.operation);
    assert.equal(f.calls.length, 0);
    assert.equal(f.controller.noticeTarget.hidden, true);
});

test('disconnect cancels the delayed lookup before it contacts a relay', async () => {
    let lookups = 0;
    const f = await fixture(async () => { lookups++; return { status: 'empty' }; }, async () => {
        throw new Error('unexpected upload');
    });
    f.controller.connect();
    const operation = f.controller.operation;
    f.controller.disconnect();
    assert.equal(operation.signal.aborted, true);
    assert.equal(f.controller.operation, null);
    assert.equal(lookups, 0);
});
