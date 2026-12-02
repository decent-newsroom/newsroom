import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { createContext, SourceTextModule } from 'node:vm';
import test from 'node:test';

const source = await readFile(new URL('../../assets/controllers/content/relay_feed_controller.js', import.meta.url), 'utf8');

async function fixture(active = false) {
    const requests = [];
    const streams = [];
    const timers = new Map();
    let response = { ok: true, json: async () => ({ ok: true, active }) };
    class EventSource {
        static CLOSED = 2;
        constructor(url) { this.url = url; streams.push(this); }
        close() { this.closed = true; }
    }
    const context = createContext({
        URL, AbortController, console, EventSource,
        window: { MercureHubUrl: 'https://hub.example/.well-known/mercure' },
        document: { querySelector: () => null },
        setInterval: (fn) => { const id = timers.size + 1; timers.set(id, fn); return id; },
        clearInterval: (id) => timers.delete(id),
        fetch: async (...args) => { requests.push(args); return response; },
    });
    const module = new SourceTextModule(source, { context });
    await module.link(async () => {
        const dependency = new SourceTextModule('export class Controller {}', { context });
        await dependency.link(() => {});
        return dependency;
    });
    await module.evaluate();
    const controller = new module.namespace.default();
    Object.assign(controller, {
        activeValue: active, topicValue: '/relay-feed/0123456789abcdef',
        statusUrlValue: '/relay-feed/0123456789abcdef/keepalive',
        observingLabelValue: 'Observing', inactiveLabelValue: 'Inactive', offlineLabelValue: 'Unavailable',
        listTarget: { querySelectorAll: () => [] },
        hasCountTarget: true, countTarget: {},
        hasIndicatorTarget: true, indicatorTarget: {},
        hasStatusTarget: true, statusTarget: {},
    });
    return { controller, requests, streams, timers, setResponse: (value) => { response = value; } };
}

test('mount, periodic status reads and Turbo reconnect never POST or renew relay work', async () => {
    const { controller, requests, streams, timers } = await fixture();
    for (let mount = 0; mount < 2; mount++) {
        controller.connect();
        await new Promise(setImmediate);
        streams.at(-1).onopen();
        assert.equal(controller.statusTarget.textContent, 'Inactive');
        for (const tick of timers.values()) tick();
        await new Promise(setImmediate);
        controller.disconnect();
        assert.equal(timers.size, 0);
        assert.equal(streams.at(-1).closed, true);
    }
    assert.equal(requests.length, 4);
    assert.ok(requests.every(([url, options]) => url.endsWith('/keepalive') && options.method === 'GET' && options.cache === 'no-store'));
});

test('existing stream remains observable but hub connection alone is not relay activity', async () => {
    const { controller, streams, setResponse } = await fixture(true);
    controller.connect();
    await new Promise(setImmediate);
    streams[0].onopen();
    assert.equal(controller.statusTarget.textContent, 'Observing');
    setResponse({ ok: true, json: async () => ({ ok: true, active: false }) });
    await controller._readStatus();
    assert.equal(controller.statusTarget.textContent, 'Inactive');
    streams[0].onopen();
    assert.equal(controller.statusTarget.textContent, 'Inactive');
    controller.disconnect();
});

test('HTTP and stream failures display unavailable without starting work', async () => {
    const { controller, streams, requests, setResponse } = await fixture(true);
    controller.connect();
    await new Promise(setImmediate);
    streams[0].onopen();
    streams[0].onerror();
    assert.equal(controller.statusTarget.textContent, 'Unavailable');
    setResponse({ ok: false, status: 404 });
    await controller._readStatus();
    streams[0].onopen();
    assert.equal(controller.statusTarget.textContent, 'Unavailable');
    assert.ok(requests.every(([, options]) => options.method === 'GET'));
    controller.disconnect();
});

test('disconnect aborts pending status and never applies its late result', async () => {
    const { controller, requests, setResponse } = await fixture(true);
    let resolve;
    setResponse({ ok: true, json: () => new Promise((done) => { resolve = done; }) });
    controller.connect();
    await new Promise(setImmediate);
    controller.disconnect();
    resolve({ ok: true, active: false });
    await new Promise(setImmediate);
    assert.equal(requests[0][1].signal.aborted, true);
    assert.equal(controller.activeValue, true);
});
