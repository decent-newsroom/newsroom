import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import test from 'node:test';
import { createContext, runInContext, SourceTextModule } from 'node:vm';

const source = await readFile(new URL('../../public/service-worker.js', import.meta.url), 'utf8');
const legacyWorker = await readFile(new URL('../../public/chat-sw.js', import.meta.url), 'utf8');
const origin = 'https://newsroom.test';
const asset = '/assets/styles/theme-abC_12-.css';
const assetCache = 'newsroom-assets-v3';

function fixture(script = source) {
  const handlers = new Map();
  const stores = new Map();
  const log = [];
  const caches = {
    keys: async () => [...stores.keys()],
    delete: async (name) => stores.delete(name),
    open: async (name) => {
      if (!stores.has(name)) stores.set(name, new Map());
      const entries = stores.get(name);
      return {
        keys: async () => [...entries.keys()],
        match: async (request) => entries.get(request.url ?? request),
        put: async (request, response) => entries.set(request.url ?? request, response),
      };
    },
  };
  let response = new Response('body', { headers: {
    'Content-Type': 'text/css', 'Cache-Control': 'public, max-age=31536000, immutable',
  } });
  Object.defineProperty(response, 'type', { value: 'basic' });
  const self = {
    location: new URL(origin),
    addEventListener: (type, callback) => handlers.set(type, callback),
    skipWaiting: async () => log.push('skipWaiting'),
    clients: { claim: async () => log.push('claim') },
  };
  const context = createContext({
    self, caches, URL,
    importScripts(path) {
      assert.equal(path, '/service-worker.js');
      runInContext(source, context);
    },
    fetch: async (request) => {
      const url = request.url ?? request;
      log.push(url);
      if (url === '/assets/manifest.json') {
        return Response.json({ 'styles/01-base/theme.css': asset, 'app.js': '/account.js' });
      }
      return response;
    },
  });
  runInContext(script, context);
  async function dispatch(type, options = {}) {
    let reply;
    const jobs = [];
    handlers.get(type)({ ...options, waitUntil: job => jobs.push(job), respondWith: job => { reply = job; } });
    const result = await reply;
    await Promise.all(jobs);
    return result;
  }
  const get = (path, options) => dispatch('fetch', { request: new Request(new URL(path, origin), options) });
  return { caches, stores, response, log, dispatch, get, self };
}

async function controllerModules(context) {
  const base = new URL('../../assets/controllers/', import.meta.url);
  const registration = new SourceTextModule(await readFile(new URL('utility/service_worker_registration.js', base), 'utf8'), { context });
  const stimulus = new SourceTextModule('export class Controller {}', { context });
  async function load(path) {
    const url = new URL(path, base);
    const module = new SourceTextModule(await readFile(url, 'utf8'), { context });
    await module.link((specifier) => {
      if (specifier === '@hotwired/stimulus') return stimulus;
      assert.equal(new URL(specifier, url).href, new URL('utility/service_worker_registration.js', base).href);
      return registration;
    });
    await module.evaluate();
    return new module.namespace.default();
  }
  return {
    page: await load('utility/service-worker_controller.js'),
    chat: await load('chat/chat_push_controller.js'),
  };
}

test('install warms only versioned public assets and activation clears old app caches', async () => {
  const f = fixture();
  for (const name of ['newsroom-runtime-v2', 'newsroom-static-v1', 'newsroom-assets-v2', 'other-app']) {
    await f.caches.open(name);
  }
  await f.dispatch('install');
  await f.dispatch('activate');
  assert.deepEqual([...f.stores.keys()].sort(), [assetCache, 'other-app']);
  assert.deepEqual([...f.stores.get(assetCache).keys()], [origin + asset]);
  assert.ok(f.log.includes('claim'));
  f.log.length = 0;
  assert.equal(await (await f.get(asset)).text(), 'body');
  assert.deepEqual(f.log, []);
});

test('viewer documents, APIs and cross-origin or unversioned assets bypass the worker', async () => {
  const f = fixture();
  for (const path of ['/', '/home/stream', '/discover', '/api/profile', '/p/alice', '/article/test',
    '/assets/app.js', '/assets/manifest.json', asset + '?user=alice', 'https://other.test' + asset]) {
    assert.equal(await f.get(path), undefined);
  }
  for (const options of [{ method: 'POST' }, { headers: { Authorization: 'token' } },
    { headers: { Range: 'bytes=0-8' } }, { cache: 'no-store' }]) {
    assert.equal(await f.get(asset, options), undefined);
  }
  assert.equal(f.stores.size, 0);
  assert.deepEqual(f.log, []);
});

test('cache misses preserve the response and only store immutable public assets', async () => {
  for (const [header, value] of [['Cache-Control', 'private, no-store'], ['Content-Type', 'text/html'],
    ['Cache-Control', 'public, immutable, no-store'], ['Vary', 'Cookie']]) {
    const f = fixture();
    f.response.headers.set(header, value);
    assert.equal(await f.get(asset), f.response);
    assert.equal(f.stores.get(assetCache).size, 0);
  }
  const f = fixture();
  assert.equal(await f.get(asset), f.response);
  await f.get(asset);
  assert.deepEqual(f.log, [origin + asset]);
});

test('the body registers once after load through Turbo reconnects without a bootstrap API request', async () => {
  const template = await readFile(new URL('../../templates/base.html.twig', import.meta.url), 'utf8');
  assert.match(template, /<body\s+data-controller="[^"]*\butility--service-worker\b/);
  const calls = [];
  const window = new EventTarget();
  const document = { readyState: 'loading' };
  const context = createContext({ window, document, AbortController, navigator: { serviceWorker: {
    register: async (url) => calls.push(url),
  } } });
  const { page: controller } = await controllerModules(context);
  controller.connect();
  controller.disconnect();
  window.dispatchEvent(new Event('load'));
  assert.deepEqual(calls, []);
  controller.connect();
  assert.deepEqual(calls, []);
  document.readyState = 'complete';
  window.dispatchEvent(new Event('load'));
  controller.disconnect();
  controller.connect();
  assert.deepEqual(calls, ['/service-worker.js']);
});

test('chat permission and ordinary page registration share the existing root push subscription', async () => {
  const calls = [];
  const subscribed = { endpoint: 'https://push.example.test/existing' };
  const existing = { pushManager: { getSubscription: async () => { calls.push('getSubscription'); return subscribed; } } };
  const serviceWorker = {
    register: async (url) => { calls.push(url); return existing; },
    ready: Promise.resolve(existing),
  };
  const context = createContext({
    navigator: { serviceWorker }, Notification: { requestPermission: async () => 'granted' },
    window: {}, document: { readyState: 'complete' }, AbortController,
  });
  const { chat, page } = await controllerModules(context);
  const request = chat.requestPermission();
  page.connect();
  await request;
  assert.deepEqual(calls, ['/service-worker.js', 'getSubscription']);
});

test('both worker URLs display chat push and open the group when clicked', async () => {
  for (const script of [source, legacyWorker]) {
    const f = fixture(script);
    const notifications = [];
    const opened = [];
    f.self.registration = { showNotification: async (title, options) => notifications.push({ title, options }) };
    f.self.clients.matchAll = async () => [];
    f.self.clients.openWindow = async (url) => opened.push(url);
    const data = { json: () => ({ groupSlug: 'news', groupName: 'News', senderDisplayName: 'Ada' }) };
    await f.dispatch('push', { data });
    assert.equal(notifications.length, 1);
    assert.equal(notifications[0].title, 'News');
    assert.equal(notifications[0].options.body, 'Ada sent a message');
    await f.dispatch('notificationclick', { notification: { close() {}, data: notifications[0].options.data } });
    assert.deepEqual(opened, ['/groups/news']);
    f.self.clients.matchAll = async () => [{ visibilityState: 'visible', url: origin + '/groups/news' }];
    await f.dispatch('push', { data });
    assert.equal(notifications.length, 1);
  }
});
