const SHELL_CACHE = 'salampos-shell-v5';
const ASSET_CACHE = 'salampos-assets-v5';
const ACTIVE_CACHES = [SHELL_CACHE, ASSET_CACHE];

const STATIC_ASSETS = [
  './',
  './manifest.json',
  './favicon.svg',
  './icon-192.svg',
];

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(SHELL_CACHE).then((cache) => cache.addAll(STATIC_ASSETS))
  );
  self.skipWaiting();
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys().then((keys) =>
      Promise.all(
        keys.map((key) => {
          if (!ACTIVE_CACHES.includes(key)) {
            return caches.delete(key);
          }
          return undefined;
        })
      )
    )
  );
  self.clients.claim();
});

self.addEventListener('fetch', (event) => {
  if (event.request.method !== 'GET') {
    return;
  }

  const url = new URL(event.request.url);

  // Jangan pernah cache respons API di Service Worker (data operasional dikelola IndexedDB per tenant/user)
  if (url.pathname.includes('/api/')) {
    return;
  }

  // Network-first untuk dokumen HTML / navigasi (shell aplikasi)
  if (event.request.mode === 'navigate' || event.request.destination === 'document') {
    event.respondWith(
      fetch(event.request)
        .then((networkResponse) => {
          if (networkResponse && networkResponse.status === 200) {
            const responseToCache = networkResponse.clone();
            caches.open(SHELL_CACHE).then((cache) => cache.put(event.request, responseToCache));
          }
          return networkResponse;
        })
        .catch(() =>
          caches.open(SHELL_CACHE).then((cache) =>
            cache.match(event.request).then((res) => res || cache.match('./'))
          )
        )
    );
    return;
  }

  // Cache-first + background revalidation untuk aset statis (JS/CSS/font/gambar)
  event.respondWith(
    caches.open(ASSET_CACHE).then((cache) =>
      cache.match(event.request).then((cachedResponse) => {
        const networkFetch = fetch(event.request)
          .then((networkResponse) => {
            if (networkResponse && networkResponse.status === 200 && networkResponse.type === 'basic') {
              cache.put(event.request, networkResponse.clone());
            }
            return networkResponse;
          })
          .catch(() => cachedResponse);

        return cachedResponse || networkFetch;
      })
    )
  );
});
