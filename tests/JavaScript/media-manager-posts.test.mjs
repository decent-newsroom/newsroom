import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { SourceTextModule, createContext } from 'node:vm';
import test from 'node:test';

const source = await readFile(new URL('../../assets/controllers/media/media-library_controller.js', import.meta.url), 'utf8');
const template = await readFile(new URL('../../templates/media_manager/index.html.twig', import.meta.url), 'utf8');

async function fixture(fetch) {
    const context = createContext({ AbortController, URLSearchParams, fetch, console });
    const module = new SourceTextModule(source, { context });
    await module.link(async () => {
        const dependency = new SourceTextModule('export class Controller {}', { context });
        await dependency.link(() => {});
        return dependency;
    });
    await module.evaluate();
    const controller = new module.namespace.default();
    const grid = {
        innerHTML: 'old asset',
        replaceChildren() { this.innerHTML = ''; },
    };
    Object.assign(controller, {
        scopeValue: 'posts', providerValue: '', filterValue: 'all', pubkeyValue: 'author',
        postsUnavailableValue: 'translated unavailable', pageValue: 0,
        gridTarget: grid, statusTarget: { textContent: '' }, loadMoreTarget: { hidden: false },
    });
    return controller;
}

test('posts show the translated unavailable state with no request or stale assets', async () => {
    let requests = 0;
    const controller = await fixture(() => { requests++; throw new Error('unexpected request'); });
    for (const filter of ['all', 'pictures', 'videos', 'short-videos']) {
        controller.filterValue = filter;
        await controller.loadContent();
        assert.equal(controller.statusTarget.textContent, 'translated unavailable');
        assert.equal(controller.gridTarget.innerHTML, '');
        assert.equal(controller.loadMoreTarget.hidden, true);
    }
    assert.equal(requests, 0);
    assert.match(template, /data-media--media-library-posts-unavailable-value="{{ 'media_manager\.posts_unavailable'\|trans }}"/);
});

test('assets still load and a late asset response cannot overwrite posts status', async () => {
    let resolve;
    let requests = 0;
    const controller = await fixture(() => {
        requests++;
        return new Promise((done) => { resolve = done; });
    });
    controller.scopeValue = 'assets';
    const pending = controller.loadContent();
    controller.scopeValue = 'posts';
    await controller.loadContent();
    resolve({ ok: true, json: async () => ({ uploads: [], total: 0 }) });
    await pending;
    assert.equal(requests, 1);
    assert.equal(controller.statusTarget.textContent, 'translated unavailable');
    assert.equal(controller.gridTarget.innerHTML, '');
    assert.equal(controller.loadMoreTarget.hidden, true);

    controller.scopeValue = 'assets';
    const next = controller.loadContent();
    resolve({ ok: true, json: async () => ({ uploads: [], total: 0 }) });
    await next;
    assert.equal(requests, 2);
    assert.equal(controller.statusTarget.textContent, 'Showing 0 of 0 uploads');
    assert.match(controller.gridTarget.innerHTML, /Upload media to a provider/);
});

test('selected provider still uses the external asset listing', async () => {
    const requests = [];
    const controller = await fixture(async (url) => {
        requests.push(url);
        return { json: async () => ({ assets: [], count: 0 }), ok: true };
    });
    controller.scopeValue = 'assets';
    controller.providerValue = 'example';
    await controller.loadContent();
    assert.match(requests[0], /^\/api\/media\/assets\?/);
    assert.match(requests[0], /provider=example/);
    assert.match(requests[1], /^\/api\/user-uploads\?/);
});
