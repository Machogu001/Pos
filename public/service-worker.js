// Unified service worker for Bremac POS
// Use `var` and global self properties to make the script idempotent and
// avoid SyntaxErrors if the file is accidentally concatenated/served twice.
var CACHE_NAME = (self.__BREMAC_CACHE_NAME__ = self.__BREMAC_CACHE_NAME__ || 'bremac-pos-cache-v6');
var ASSETS_TO_CACHE = (self.__BREMAC_ASSETS__ = self.__BREMAC_ASSETS__ || [
  './offline.html',
  './pwa-icons/mobile-app-192.png',
  './pwa-icons/mobile-app-512.png',
  './favicon-bremac360.ico'
]);

// Helpful debug log to identify which SW file the browser actually evaluated
try {
  // eslint-disable-next-line no-console
  console.log('Bremac SW loaded', CACHE_NAME);
} catch (e) {}

self.addEventListener('install', (event) => {
  event.waitUntil((async () => {
    const cache = await caches.open(CACHE_NAME);
    // Add assets one-by-one and ignore failures so install doesn't fail entirely
    await Promise.all(ASSETS_TO_CACHE.map(async (url) => {
      try {
        // Use Request to preserve relative resolution
        const req = new Request(url, { credentials: 'same-origin', cache: 'reload' });
        const res = await fetch(req);
        if (res && res.ok) {
          await cache.put(req, res.clone());
        } else {
          // skip non-ok responses
          console.warn('SW: skipping cache of', url, 'status:', res && res.status);
        }
      } catch (e) {
        // network or CORS error, skip this asset
        console.warn('SW: failed to cache', url, e);
      }
    }));
  })());
  // Activate the new worker as soon as it's finished installing
  try { self.skipWaiting(); } catch (e) { /* noop */ }
});

self.addEventListener('activate', (event) => {
  event.waitUntil((async () => {
    const keys = await caches.keys();
    await Promise.all(keys.filter((key) => key.startsWith('bremac-pos-cache-') && key !== CACHE_NAME)
      .map((key) => caches.delete(key)));
    await self.clients.claim();
  })());
});

self.addEventListener('fetch', (event) => {
  const req = event.request;
  const url = new URL(req.url);
  const offlineAssets = ASSETS_TO_CACHE.map((asset) => new URL(asset, self.registration.scope).href);
  const isOfflineAsset = offlineAssets.includes(url.href);
  // Authenticated pages, scripts and API/payment requests use the browser's
  // normal network path; an installed app must not replay old POS responses.
  if (req.method !== 'GET' || url.origin !== self.location.origin ||
      (req.mode !== 'navigate' && !isOfflineAsset)) return;

  event.respondWith(
    (async () => {
      try {
        return await fetch(req);
      } catch (err) {
        const cache = await caches.open(CACHE_NAME);
        if (req.mode === 'navigate') {
          const offline = await cache.match(new URL('./offline.html', self.registration.scope).href);
          if (offline) return offline;
        } else if (isOfflineAsset) {
          const cached = await cache.match(req);
          if (cached) return cached;
        }

        return new Response('', {
          status: 503,
          statusText: 'Service Unavailable',
        });
      }
    })()
  );
});
