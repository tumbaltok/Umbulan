const CACHE_PREFIX = 'meta-umbulan-pwa';
const CACHE_VERSION = 'v-93087d980b'; // __SW_VERSION_MARKER__

const CORE_CACHE = `${CACHE_PREFIX}-core-${CACHE_VERSION}`;
const STATIC_CACHE = `${CACHE_PREFIX}-static-${CACHE_VERSION}`;
const CDN_CACHE = `${CACHE_PREFIX}-cdn-${CACHE_VERSION}`;

const ACTIVE_CACHES = new Set([CORE_CACHE, STATIC_CACHE, CDN_CACHE]);

const ALLOWED_CDN_ORIGINS = new Set([
    'https://cdnjs.cloudflare.com',
    'https://fonts.googleapis.com',
    'https://fonts.gstatic.com',
    'https://cdn.jsdelivr.net',
    'https://unpkg.com',
]);

// Endpoint sensitif/dinamis/CSRF/IDOR yang WAJIB Network-Only (tidak pernah disimpan di Cache Storage)
const SENSITIVE_PATH_PATTERNS = [
    /^\/attachments\//,
    /^\/storage\//,
    /^\/cuti\/\d+\/cetak/,
    /^\/car\/print\/\d+/,
    /^\/mpr\/cetak\/\d+/,
    /^\/admin\/record\/.*export/,
    /^\/cuti\/riwayat\/\d+\/detail/,
    /^\/admin\/karyawan\/\d+\/detail/,
    /^\/login/,
    /^\/register/,
    /^\/logout/,
    /^\/forgot-password/,
    /^\/forgot/,
    /^\/email\//,
    /^\/up$/,
];

const CORE_PRECACHE_URLS = [
    '/offline.html',
    '/manifest.webmanifest',
    '/pwa-register.js',
    '/favicon.ico',
    '/icons/icon-192x192.png',
    '/icons/icon-512x512.png',
    '/icons/icon-maskable-192x192.png',
    '/icons/icon-maskable-512x512.png',
    '/icons/apple-touch-icon.png',
    '/images/iconfav.png',
    '/images/logo-circle.png',
    /*__VITE_PRECACHE_START__*/
    '/build/assets/app-DTM0SyDB.css',
    '/build/assets/app-r7y4DQCO.js',
    '/build/assets/fonts-DkuEHybc.css',
    '/build/assets/instrument-sans-400-normal-D1W7dsQl.woff',
    '/build/assets/instrument-sans-400-normal-DRC__1Mx.woff2',
    '/build/assets/instrument-sans-400-normal-Q_nF8v4l.woff2',
    '/build/assets/instrument-sans-400-normal-r32jotim.woff',
    '/build/assets/instrument-sans-500-normal-CAxz3nsc.woff',
    '/build/assets/instrument-sans-500-normal-CTEe1bJa.woff2',
    '/build/assets/instrument-sans-500-normal-Dk9ku72i.woff2',
    '/build/assets/instrument-sans-500-normal-Z6ESRlEs.woff',
    '/build/assets/instrument-sans-600-normal-B7fBEWYG.woff2',
    '/build/assets/instrument-sans-600-normal-B9e8oLYv.woff',
    '/build/assets/instrument-sans-600-normal-BsaQcF38.woff2',
    '/build/assets/instrument-sans-600-normal-DMks36a2.woff',
    /*__VITE_PRECACHE_END__*/
];

self.addEventListener('install', (event) => {
    event.waitUntil((async () => {
        const cache = await caches.open(CORE_CACHE);
        await Promise.allSettled(
            CORE_PRECACHE_URLS.map(async (assetUrl) => {
                try {
                    const req = new Request(assetUrl, { cache: 'reload' });
                    const res = await fetch(req);
                    if (res && res.ok) {
                        await cache.put(assetUrl, res);
                    }
                } catch (_) {
                    // Lewati aset gagal agar instalasi service worker tidak terblokir
                }
            })
        );
    })());
});

self.addEventListener('activate', (event) => {
    event.waitUntil((async () => {
        const existingKeys = await caches.keys();
        await Promise.all(
            existingKeys
                .filter((key) => key.startsWith(`${CACHE_PREFIX}-`) && !ACTIVE_CACHES.has(key))
                .map((key) => caches.delete(key))
        );
        await self.clients.claim();
    })());
});

self.addEventListener('message', (event) => {
    if (event.data && event.data.type === 'SKIP_WAITING') {
        self.skipWaiting();
    }
});

self.addEventListener('fetch', (event) => {
    const { request } = event;

    // 1. Jangan pernah mencegat mutasi HTTP (POST/PUT/PATCH/DELETE + token CSRF) atau protokol non-HTTP(S)
    if (request.method !== 'GET') {
        return;
    }

    let url;
    try {
        url = new URL(request.url);
    } catch (_) {
        return;
    }

    if (url.protocol !== 'http:' && url.protocol !== 'https:') {
        return;
    }

    const isSameOrigin = url.origin === self.location.origin;

    // 2. Navigasi halaman HTML: Selalu Network-First agar sesi autentikasi & token CSRF tetap segar,
    //    serta TIDAK pernah menyimpan HTML terautentikasi di cache; fallback ke offline.html saat offline.
    if (request.mode === 'navigate') {
        event.respondWith((async () => {
            try {
                return await fetch(request);
            } catch (_) {
                const offlinePage = await caches.match('/offline.html');
                return offlinePage || new Response(
                    'Koneksi internet terputus. Silakan periksa jaringan Anda.',
                    { status: 503, headers: { 'Content-Type': 'text/plain; charset=utf-8' } }
                );
            }
        })());
        return;
    }

    // 3. Permintaan lintas origin non-CDN (misal API eksternal hari libur): langsung Network-Only
    if (!isSameOrigin) {
        if (ALLOWED_CDN_ORIGINS.has(url.origin)) {
            event.respondWith(staleWhileRevalidate(request, CDN_CACHE, true));
        }
        return;
    }

    // 4. Rute sensitif, lampiran privat (IDOR), PDF cetak, tanda tangan & ekspor CSV: Network-Only tanpa caching
    if (SENSITIVE_PATH_PATTERNS.some((pattern) => pattern.test(url.pathname))) {
        return;
    }

    // 5. Asset hasil build Vite (/build/*): Cache-First karena sudah memiliki content-hash unik
    if (url.pathname.startsWith('/build/')) {
        event.respondWith(cacheFirst(request, CORE_CACHE));
        return;
    }

    // 6. Aset statis publik (/icons/*, /images/*, manifest, sw helper, favicon)
    if (
        url.pathname.startsWith('/icons/') ||
        url.pathname.startsWith('/images/') ||
        url.pathname === '/manifest.webmanifest' ||
        url.pathname === '/offline.html' ||
        url.pathname === '/pwa-register.js' ||
        url.pathname === '/favicon.ico'
    ) {
        event.respondWith(staleWhileRevalidate(request, STATIC_CACHE, false));
    }
});

async function cacheFirst(request, cacheName) {
    const cache = await caches.open(cacheName);
    const cached = await cache.match(request);
    if (cached) {
        return cached;
    }

    const networkResponse = await fetch(request);
    if (networkResponse && networkResponse.ok && networkResponse.type === 'basic') {
        cache.put(request, networkResponse.clone());
    }
    return networkResponse;
}

async function staleWhileRevalidate(request, cacheName, allowOpaque) {
    const cache = await caches.open(cacheName);
    const cached = await cache.match(request);

    const networkPromise = fetch(request)
        .then((response) => {
            const isCacheable = response && (response.ok || (allowOpaque && response.type === 'opaque'));
            if (isCacheable) {
                cache.put(request, response.clone());
            }
            return response;
        })
        .catch(() => null);

    if (cached) {
        return cached;
    }

    const networkResponse = await networkPromise;
    if (networkResponse) {
        return networkResponse;
    }

    return new Response('', { status: 504, statusText: 'Gateway Timeout' });
}

self.addEventListener('push', (event) => {
    let payload = {};
    if (event.data) {
        try {
            payload = event.data.json();
        } catch (_) {
            payload = {
                title: 'Portal META Umbulan',
                body: event.data.text() || 'Anda memiliki pembaruan notifikasi baru.',
            };
        }
    }

    const title = payload.title || 'Portal META Umbulan';
    const targetUrl = (payload.data && payload.data.url) || payload.url || '/dashboard';
    const options = {
        body: payload.body || 'Ada pembaruan pengajuan di portal karyawan.',
        icon: payload.icon || '/icons/icon-192x192.png',
        badge: payload.badge || '/icons/icon-192x192.png',
        tag: payload.tag || 'umbulan-portal-notif',
        renotify: true,
        vibrate: [150, 75, 150],
        data: {
            ...(payload.data || {}),
            url: targetUrl,
        },
    };

    event.waitUntil((async () => {
        await self.registration.showNotification(title, options);
        const windowClients = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
        for (const client of windowClients) {
            client.postMessage({
                type: 'UMBULAN_PUSH_RECEIVED',
                payload,
            });
        }
    })());
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const rawUrl = (event.notification.data && event.notification.data.url) || '/dashboard';
    const resolvedUrl = new URL(rawUrl, self.location.origin).href;

    event.waitUntil((async () => {
        const windowClients = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
        for (const client of windowClients) {
            if (client.url.startsWith(self.location.origin) && 'focus' in client) {
                await client.focus();
                if ('navigate' in client) {
                    try {
                        await client.navigate(resolvedUrl);
                    } catch (_) {
                        // Abaikan jika navigate tidak diizinkan pada tab tertentu
                    }
                }
                return;
            }
        }
        if (self.clients.openWindow) {
            await self.clients.openWindow(resolvedUrl);
        }
    })());
});
