const ASSET_CACHE = 'newsroom-assets-v3';
const LEGACY_CACHE = /^newsroom(?:-(?:static|assets|runtime))?-v[12]$/;

const CORE_ASSETS = [
  'app.js', 'bootstrap.js', 'styles/01-base/fonts.css', 'styles/01-base/theme.css',
  'styles/02-layout/layout.css', 'styles/02-layout/shell.css',
  'icons/web-app-manifest-192x192.png', 'icons/web-app-manifest-512x512.png',
];

// Chat notifications share the root registration and its existing push subscription.
self.addEventListener('push', (event) => {
    const data = event.data?.json() ?? {};

    // Suppress notification if the user is already viewing this group's chat tab
    event.waitUntil(
        self.clients.matchAll({ type: 'window', includeUncontrolled: true })
            .then(clients => {
                const chatTabVisible = clients.some(c =>
                    c.visibilityState === 'visible' &&
                    c.url.includes(`/groups/${data.groupSlug}`)
                );
                if (chatTabVisible) return; // user is already looking at it

                return self.registration.showNotification(
                    data.groupName || 'Chat',
                    {
                        body: `${data.senderDisplayName || 'Someone'} sent a message`,
                        icon: '/favicon.ico',
                        tag: `chat-${data.groupSlug}`, // collapse repeat notifications per group
                        renotify: true,
                        data: { url: `/groups/${data.groupSlug}` }
                    }
                );
            })
    );
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const url = event.notification.data?.url || '/groups';

    event.waitUntil(
        self.clients.matchAll({ type: 'window' })
            .then(clients => {
                const existing = clients.find(c => c.url.includes(url));
                if (existing) return existing.focus();
                return self.clients.openWindow(url);
            })
    );
});

function isVersionedAsset(url) {
  // AssetMapper 7.4 uses a seven-character base64url digest before the extension.
  return url.origin === self.location.origin && !url.search && url.pathname.startsWith('/assets/')
    && /-[\w-]{7}\.(?:js|css|woff2?|ttf|svg|ico|png|jpe?g|gif|webp|avif)$/i.test(url.pathname);
}

function canStore(response) {
  const policy = response.headers.get('Cache-Control') || '';
  const vary = response.headers.get('Vary') || '';
  const mime = response.headers.get('Content-Type') || '';
  return response.status === 200 && !response.redirected && response.type === 'basic'
    && /\bpublic\b/i.test(policy) && /\bimmutable\b/i.test(policy)
    && !/\b(?:private|no-store|no-cache)\b/i.test(policy)
    && !/(?:cookie|authorization|\*)/i.test(vary)
    && /^(?:text\/(?:css|javascript)|application\/(?:javascript|font-woff)|font\/[^;]+|image\/[^;]+)(?:;|$)/i.test(mime);
}

async function warmCoreAssets() {
  // The unversioned manifest itself can change with every deployment.
  const manifestResponse = await fetch('/assets/manifest.json', { cache: 'no-store', credentials: 'omit' });
  if (!manifestResponse.ok) return;
  const manifest = await manifestResponse.json();
  const cache = await caches.open(ASSET_CACHE);
  await Promise.all(CORE_ASSETS.map(async (logicalPath) => {
    if (typeof manifest[logicalPath] !== 'string') return;
    const url = new URL(manifest[logicalPath], self.location.origin);
    if (!isVersionedAsset(url) || await cache.match(url.href)) return;
    const response = await fetch(url.href, { credentials: 'omit' });
    if (canStore(response)) await cache.put(url.href, response);
  }));
}

self.addEventListener('install', (event) => {
  // An unavailable manifest or full storage must not prevent a privacy upgrade.
  event.waitUntil(Promise.all([self.skipWaiting(), warmCoreAssets().catch(() => {})]));
});

self.addEventListener('activate', (event) => {
  event.waitUntil((async () => {
    const names = await caches.keys();
    await Promise.all(names.filter(name => LEGACY_CACHE.test(name)).map(name => caches.delete(name)));
    await self.clients.claim();
  })());
});

self.addEventListener('fetch', (event) => {
  const request = event.request;
  if (request.method !== 'GET' || request.mode === 'navigate' || !isVersionedAsset(new URL(request.url))
    || request.headers.has('Authorization') || request.headers.has('Range')
    || ['no-store', 'no-cache', 'reload'].includes(request.cache)) return;

  event.respondWith((async () => {
    const cache = await caches.open(ASSET_CACHE).catch(() => null);
    const cached = cache && await cache.match(request).catch(() => null);
    if (cached) return cached;

    const response = await fetch(request);
    if (cache && canStore(response)) {
      // Start serving the body immediately, even while Cache Storage writes it.
      event.waitUntil(cache.put(request, response.clone()).catch(() => {}));
    }
    return response;
  })());
});

self.addEventListener('message', (event) => {
  switch (event.data?.type) {
    case 'SKIP_WAITING':
      event.waitUntil(self.skipWaiting());
      break;
    case 'GET_CACHE_STATUS':
      event.waitUntil((async () => {
        const cache = await caches.open(ASSET_CACHE);
        const keys = await cache.keys();
        event.ports[0]?.postMessage({ type: 'CACHE_STATUS', status: { [ASSET_CACHE]: keys.length } });
      })().catch(() => event.ports[0]?.postMessage({ type: 'CACHE_STATUS_ERROR' })));
      break;
    case 'REFRESH_CACHE':
    case 'REFRESH_ASSET_CACHE':
    case 'PRELOAD_CORE_ASSETS':
      event.waitUntil((async () => {
        if (event.data.type !== 'PRELOAD_CORE_ASSETS') await caches.delete(ASSET_CACHE);
        await warmCoreAssets();
        event.source?.postMessage({ type: 'CACHE_UPDATED' });
      })().catch(() => event.source?.postMessage({ type: 'CACHE_ERROR' })));
      break;
  }
});
