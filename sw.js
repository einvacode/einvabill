/* EinvaBill service worker.
 *
 * Rules, in order of importance for a billing app:
 *   1. Never answer a page from the cache. A stale invoice, balance or customer
 *      list is worse than an honest "no connection" notice, and on a shared
 *      phone it could show one user's data to the next.
 *   2. Never touch anything that is not a plain GET, so payments, edits and the
 *      WhatsApp proxy always go straight to the server.
 *   3. Cache immutable/versioned shell assets (CSS with ?v=mtime, icons, logos,
 *      and CORS font/icon CDN assets) so page transitions inside the PWA feel
 *      instant without waiting on repeated downloads.
 *
 * Bump VERSION whenever the shell files change; old caches are dropped on
 * activate.
 */
const VERSION = 'einvabill-shell-v6';
const CDN_CACHE = 'einvabill-cdn-v1';
const ALLOWED_CACHES = new Set([VERSION, CDN_CACHE]);
const ALLOWED_CDN_HOSTS = new Set([
  'fonts.googleapis.com',
  'fonts.gstatic.com',
  'cdnjs.cloudflare.com',
]);

const SHELL = [
  'offline.html',
  'public/style.css',
  'public/ui.css',
  'public/tw-app.css',
  'public/eb-icons.css',
  'public/eb-icons.js',
  'public/icons/icon-192.png',
  'public/icons/icon-512.png',
  'public/icons/apple-touch-icon.png',
];

async function trimCache(cacheName, maxEntries) {
  const cache = await caches.open(cacheName);
  const keys = await cache.keys();
  if (keys.length <= maxEntries) return;
  await Promise.all(keys.slice(0, keys.length - maxEntries).map((k) => cache.delete(k)));
}

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(VERSION)
      // addAll fails the whole install if a single file 404s, so add them one by one.
      .then((cache) => Promise.all(SHELL.map((url) => cache.add(url).catch(() => {}))))
      .then(() => self.skipWaiting())
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(keys.filter((k) => !ALLOWED_CACHES.has(k)).map((k) => caches.delete(k))))
      .then(() => self.clients.claim())
  );
});

self.addEventListener('fetch', (event) => {
  const req = event.request;
  if (req.method !== 'GET') return;

  const url = new URL(req.url);

  // Allowed static font/icon CDNs: CacheFirst for font files, StaleWhileRevalidate for CSS.
  if (url.origin !== self.location.origin) {
    if (!ALLOWED_CDN_HOSTS.has(url.hostname)) return;
    const isFontFile = /\.(woff2?|ttf|otf)(\?|$)/i.test(url.pathname);
    event.respondWith(
      caches.open(CDN_CACHE).then(async (cache) => {
        const hit = await cache.match(req);
        if (hit && isFontFile) return hit;

        const live = fetch(req)
          .then((res) => {
            if (res && res.ok && res.status === 200) {
              cache.put(req, res.clone()).then(() => trimCache(CDN_CACHE, 40)).catch(() => {});
            }
            return res;
          })
          .catch(() => hit);

        return hit || live;
      })
    );
    return;
  }

  // Pages: straight to the network, with the offline notice as the only fallback.
  if (req.mode === 'navigate') {
    event.respondWith(
      fetch(req).catch(() => caches.match('offline.html', { ignoreSearch: true }))
    );
    return;
  }

  // Versioned CSS/JS, PWA icons, and timestamped company logos: CacheFirst for exact URL.
  const isVersionedAsset = /\/public\/(icons\/[^/]+\.png|[^/]+\.(?:css|js)|uploads\/logo[^/]*\.(jpe?g|png|webp|svg))$/i.test(url.pathname);
  if (isVersionedAsset) {
    event.respondWith(
      caches.open(VERSION).then(async (cache) => {
        const exactHit = await cache.match(req);
        if (exactHit) return exactHit;

        // Fetch fresh version (e.g. new ?v=mtime), cache it, or fall back to precached file if offline.
        try {
          const res = await fetch(req);
          if (res && res.ok && res.status === 200) {
            cache.put(req, res.clone()).then(() => trimCache(VERSION, 60)).catch(() => {});
          }
          return res;
        } catch (err) {
          const fallback = await cache.match(req, { ignoreSearch: true });
          if (fallback) return fallback;
          throw err;
        }
      })
    );
    return;
  }

  // Everything else — PHP endpoints, receipts, user uploads — is never cached.
});
