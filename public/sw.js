/**
 * Beach Finder Service Worker
 * Handles offline caching and background sync
 *
 * Only public pages may enter the offline cache. A page is refused when its
 * path is personal (isPersonalPage) or when the server marked the response
 * private/no-store, which it does for every signed-in visitor.
 * scripts/test-service-worker.js runs this file.
 */

const CACHE_VERSION = 'v2.3.0';
const CACHE_NAME = `beach-finder-${CACHE_VERSION}`;
const DATA_CACHE_NAME = `beach-finder-data-${CACHE_VERSION}`;

// Assets to cache immediately on install
const PRECACHE_ASSETS = [
    '/',
    '/offline',
    '/manifest.json',
    '/assets/css/styles.css',
    '/assets/css/tailwind.min.css',
    '/assets/css/redesign.css',
    '/assets/js/beach-plan-offline.js',
    '/assets/js/app.min.js',
    '/assets/js/map.js',
    '/assets/js/filters.js',
    '/assets/js/geolocation.js',
    '/assets/icons/icon-192x192.png',
    '/assets/icons/icon-512x512.png'
];

// Max cache entries per cache type
const MAX_IMAGE_CACHE = 200;
const MAX_DATA_CACHE = 50;

// Personal or per-visitor pages, English and Spanish. A prefix also covers the
// pages below it and the ".php" form.
const PERSONAL_PATHS = [
    '/admin', '/api', '/auth', '/login', '/logout', '/profile', '/favorites',
    '/lists', '/list', '/onboarding', '/verify', '/unsubscribe', '/quiz-results',
    '/advertise', '/go', '/ad-out', '/local-out', '/beach-day',
    '/es/iniciar-sesion', '/es/cerrar-sesion', '/es/perfil', '/es/favoritos',
    '/es/bienvenida', '/es/verificar', '/es/resultados-quiz-playa', '/es/dia-de-playa'
];
const COMPARE_PATHS = ['/compare', '/es/comparar-playas'];

/** True when a page's address alone says it is about one visitor. */
function isPersonalPage(url) {
    const path = url.pathname.replace(/\.php$/, '').replace(/\/+$/, '') || '/';
    if (PERSONAL_PATHS.some((prefix) => path === prefix || path.startsWith(prefix + '/'))) {
        return true;
    }
    // The empty comparison page is public; one with chosen beaches is not.
    return COMPARE_PATHS.includes(path) && url.search !== '';
}

/** True when the server allows this response to be kept on the device. */
function isStorable(response) {
    if (!response || !response.ok) return false;
    const control = (response.headers.get('Cache-Control') || '').toLowerCase();
    return !/(^|[\s,])(no-store|private)(?=$|[\s,=])/.test(control);
}

function isHtml(response) {
    return (response.headers.get('Content-Type') || '').toLowerCase().includes('text/html');
}

/** Keep a copy without delaying the response, and survive a full cache. */
function keepCopy(event, cacheName, response, maxEntries) {
    const copy = response.clone();
    event.waitUntil(
        caches.open(cacheName)
            .then((cache) => cache.put(event.request, copy))
            .then(() => (maxEntries ? trimCache(cacheName, maxEntries) : undefined))
            .catch(() => {})
    );
}

// Install event - cache core assets
self.addEventListener('install', (event) => {
    // Activate this updated worker immediately so fixes (e.g. the OAuth
    // duplicate-request fix below) take effect on the user's next visit
    // instead of waiting for every old-worker-controlled tab to close.
    self.skipWaiting();
    event.waitUntil(
        caches.open(CACHE_NAME)
            // Without cookies, so a signed-in visitor's home page is never stored.
            .then((cache) => cache.addAll(PRECACHE_ASSETS.map(
                (path) => new Request(path, { credentials: 'omit', cache: 'reload' })
            )))
            .catch((error) => {
                console.error('[SW] Precache failed:', error);
            })
    );
});

// Activate event - clean up old caches, disable navigation preload, claim clients
self.addEventListener('activate', (event) => {
    const currentCaches = [CACHE_NAME, DATA_CACHE_NAME];

    event.waitUntil(
        (async () => {
            // Navigation preload is intentionally DISABLED.
            //
            // When enabled, the browser fires a preload network request for every
            // navigation. Any navigation this worker does NOT answer with
            // respondWith() — notably the /auth/, /login, /logout bypass in the
            // fetch handler below — then triggers the browser's own fallback fetch
            // as well, so TWO requests reach the server for a single navigation.
            // For idempotent pages that is merely wasteful, but for
            // /auth/google/callback.php the first request consumed the one-time
            // OAuth state token and Google's single-use authorization code, so the
            // duplicate second request failed the state check and showed users
            // "Invalid request. Please try again." Disabling it (and undoing any
            // enable() left over from a previously-installed worker, since the
            // setting persists across worker updates) guarantees one request per
            // navigation.
            if (self.registration.navigationPreload) {
                await self.registration.navigationPreload.disable();
            }

            // Clean up old caches
            const cacheNames = await caches.keys();
            await Promise.all(
                cacheNames
                    .filter((name) => name.startsWith('beach-finder-') && !currentCaches.includes(name))
                    .map((name) => caches.delete(name))
            );

            // Take control of all pages immediately
            await self.clients.claim();
        })()
    );
});

/**
 * Trim a cache to a maximum number of entries, oldest first. Precached entries
 * are the oldest of all and are kept: without them there is no offline page.
 */
async function trimCache(cacheName, maxEntries) {
    const cache = await caches.open(cacheName);
    const removable = (await cache.keys()).filter((request) => {
        const url = new URL(request.url);
        return url.search !== '' || !PRECACHE_ASSETS.includes(url.pathname);
    });
    const excess = removable.slice(0, Math.max(0, removable.length - maxEntries));
    await Promise.all(excess.map((request) => cache.delete(request)));
}

// Fetch event - serve from cache, fallback to network
self.addEventListener('fetch', (event) => {
    const url = new URL(event.request.url);

    // Skip non-GET requests
    if (event.request.method !== 'GET') {
        return;
    }

    // Versioned Apex scenes use the browser HTTP cache. Do not clone large
    // packets into Cache Storage or re-fetch them in the background.
    if (url.origin === self.location.origin && /^\/3d\/pr-[0-9]{8}-[a-f0-9]{12}\//.test(url.pathname)) {
        return;
    }

    // Skip auth endpoints
    if (url.pathname.startsWith('/auth/') ||
        url.pathname.includes('login') ||
        url.pathname.includes('logout')) {
        return;
    }

    // API requests - Network first with data cache fallback
    if (url.pathname.startsWith('/api/')) {
        // For beach list/detail APIs, cache the response
        if (url.pathname.includes('beaches') || url.pathname.includes('beach-detail')) {
            event.respondWith(
                fetch(event.request)
                    .then((response) => {
                        // Beach list HTML carries the visitor's saved hearts;
                        // the detail drawer never does.
                        if (isStorable(response)
                            && (!isHtml(response) || url.pathname.includes('beach-detail'))) {
                            keepCopy(event, DATA_CACHE_NAME, response, MAX_DATA_CACHE);
                        }
                        return response;
                    })
                    .catch(() => {
                        // Try data cache for offline access
                        return caches.match(event.request)
                            .then((cached) => {
                                if (cached) return cached;
                                return new Response(
                                    JSON.stringify({ success: false, error: 'Offline - data not cached' }),
                                    { headers: { 'Content-Type': 'application/json' } }
                                );
                            });
                    })
            );
            return;
        }

        // Other API requests - network only
        event.respondWith(
            fetch(event.request)
                .catch(() => {
                    return new Response(
                        JSON.stringify({ success: false, error: 'Offline' }),
                        { headers: { 'Content-Type': 'application/json' } }
                    );
                })
        );
        return;
    }

    // Pages: network first. Public ones are kept for offline reading; personal
    // ones are never stored and fall back to the offline page.
    if (event.request.mode === 'navigate') {
        const personal = isPersonalPage(url);
        event.respondWith(
            (async () => {
                try {
                    const response = (await event.preloadResponse) || (await fetch(event.request));
                    if (!personal && !response.redirected && isStorable(response)) {
                        keepCopy(event, CACHE_NAME, response);
                    }
                    return response;
                } catch (error) {
                    const cached = personal ? undefined : await caches.match(event.request);
                    return cached || caches.match('/offline');
                }
            })()
        );
        return;
    }

    // For images - Cache first with network fallback
    if (event.request.destination === 'image') {
        event.respondWith(
            caches.match(event.request)
                .then((cached) => {
                    if (cached) return cached;

                    return fetch(event.request)
                        .then((response) => {
                            if (isStorable(response)) {
                                keepCopy(event, CACHE_NAME, response, MAX_IMAGE_CACHE);
                            }
                            return response;
                        })
                        .catch(() => {
                            // Return placeholder for failed images
                            return new Response(
                                '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 100"><rect fill="#e5e7eb" width="100" height="100"/><text x="50" y="55" text-anchor="middle" fill="#9ca3af" font-size="40">🏖️</text></svg>',
                                { headers: { 'Content-Type': 'image/svg+xml' } }
                            );
                        });
                })
        );
        return;
    }

    // For other assets (CSS, JS) - Stale while revalidate
    event.respondWith(
        caches.match(event.request)
            .then((cached) => {
                const fetchPromise = fetch(event.request)
                    .then((response) => {
                        // Page fragments fetched by scripts may be personal.
                        if (isStorable(response) && !isHtml(response)) {
                            keepCopy(event, CACHE_NAME, response);
                        }
                        return response;
                    })
                    .catch((error) => {
                        if (cached) return cached;
                        throw error;
                    });

                // Keeps the worker alive to finish the refresh behind a cached copy.
                event.waitUntil(fetchPromise.catch(() => {}));
                return cached || fetchPromise;
            })
    );
});

// Handle messages from the app
self.addEventListener('message', (event) => {
    if (event.data === 'skipWaiting') {
        self.skipWaiting();
    }

    if (event.data === 'clearCache') {
        caches.delete(CACHE_NAME);
    }
});

// Push notifications
self.addEventListener('push', (event) => {
    if (!event.data) return;

    const data = event.data.json();

    event.waitUntil(
        self.registration.showNotification(data.title || 'Beach Finder', {
            body: data.body || '',
            icon: '/assets/icons/icon-192x192.png',
            badge: '/assets/icons/icon-96x96.png',
            data: data.url || '/'
        })
    );
});

// Notification click handler
self.addEventListener('notificationclick', (event) => {
    event.notification.close();

    event.waitUntil(
        clients.openWindow(event.notification.data || '/')
    );
});
