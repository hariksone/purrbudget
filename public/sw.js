const CACHE_VERSION = 'purrbudget-pwa-v1';
const OFFLINE_URL = '/offline.html';

const PRECACHE_URLS = [
    OFFLINE_URL,
    '/manifest.webmanifest',
    '/pwa/icon-192.png',
    '/pwa/icon-512.png',
    '/pwa/apple-touch-icon.png',
];

const STATIC_ASSET_PREFIXES = [
    '/css/',
    '/js/',
    '/build/',
    '/fonts/',
    '/pwa/',
    '/images/',
];

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches
            .open(CACHE_VERSION)
            .then((cache) => cache.addAll(PRECACHE_URLS))
            .then(() => self.skipWaiting()),
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches
            .keys()
            .then((keys) =>
                Promise.all(
                    keys
                        .filter((key) => key !== CACHE_VERSION)
                        .map((key) => caches.delete(key)),
                ),
            )
            .then(() => self.clients.claim()),
    );
});

self.addEventListener('fetch', (event) => {
    const { request } = event;

    if (request.method !== 'GET') {
        return;
    }

    const url = new URL(request.url);

    if (url.origin !== self.location.origin) {
        return;
    }

    // Never intercept Livewire, auth callbacks, exports, or webhooks
    if (
        url.pathname.startsWith('/livewire/') ||
        url.pathname.startsWith('/auth/') ||
        url.pathname.startsWith('/webhooks/') ||
        url.pathname.startsWith('/transactions/export/')
    ) {
        return;
    }

    // Network-first for HTML navigation with branded offline fallback
    if (request.mode === 'navigate') {
        event.respondWith(
            fetch(request).catch(async () => {
                const cachedOffline = await caches.match(OFFLINE_URL);

                return cachedOffline || Response.error();
            }),
        );

        return;
    }

    // Stale-while-revalidate for static assets only
    const isStaticAsset =
        STATIC_ASSET_PREFIXES.some((prefix) => url.pathname.startsWith(prefix)) ||
        url.pathname === '/favicon.png' ||
        url.pathname === '/manifest.webmanifest';

    if (!isStaticAsset) {
        return;
    }

    event.respondWith(
        caches.open(CACHE_VERSION).then(async (cache) => {
            const cached = await cache.match(request);

            const networkPromise = fetch(request)
                .then((response) => {
                    if (response && response.ok && response.type === 'basic') {
                        cache.put(request, response.clone());
                    }

                    return response;
                })
                .catch(() => cached);

            return cached || networkPromise;
        }),
    );
});
