
const CACHE_NAME = 'notesphere-v11';
const RUNTIME_CACHE = 'notesphere-runtime-v2';

// Derive the base from where sw.js is served so subfolders and custom domains work too.
const BASE = self.location.pathname.replace(/sw\.js$/, '') || '/';

// Public shell only. Session pages are handled separately in RUNTIME_CACHE and
// are wiped when the user returns to the login page.
const STATIC_ASSETS = [
    BASE + 'offline.html',
    BASE + 'sw-reset.html',
    BASE + 'website/index.php',
    BASE + 'assets/icon-512-maskable.png?v=8',
    BASE + 'assets/auth-theme.css',
    BASE + 'assets/dashboard-theme.css',
    BASE + 'assets/nav-theme.css',
    BASE + 'assets/back-button.css',
    BASE + 'assets/display-settings-head.js',
    BASE + 'assets/offline-guard.js',
    BASE + 'assets/compat.js'
];

const STATIC_URLS = STATIC_ASSETS.map((path) => new URL(path, self.location.origin).href);

// Install service worker
self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(CACHE_NAME)
            .then((cache) => cache.addAll(STATIC_ASSETS))
            .catch((error) => {
                console.error('NoteSphere cache installation failed:', error);
            })
    );

    self.skipWaiting();
});

// Activate service worker and remove old caches
self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((cacheNames) =>
                Promise.all(
                    cacheNames
                        .filter((name) => name !== CACHE_NAME && name !== RUNTIME_CACHE)
                        .map((name) => caches.delete(name))
                )
            )
            .then(() => self.clients.claim())
    );
});

// Pages that may be kept for offline viewing. Auth/API and anything with a
// token or reset parameter are never cached.
function isOfflinePage(url) {
    const path = url.pathname.toLowerCase();
    const query = url.search.toLowerCase();

    if (path.includes('/auth/') || path.includes('/api/') || path.includes('/includes/')) {
        return false;
    }
    if (/token|csrf|reset|verify|password/.test(query)) {
        return false;
    }
    return path.endsWith('.php') || path.endsWith('/');
}

// Navigation: network first. Cache the last successful page for offline use.
// When the network fails, replay that page, then fall back to the offline shell.
self.addEventListener('fetch', (event) => {
    const request = event.request;
    const url = new URL(request.url);

    if (request.method !== 'GET' || url.origin !== self.location.origin) {
        return;
    }

    if (request.mode === 'navigate') {
        event.respondWith((async () => {
            // The offline prompt and its reset page always come from the shell.
            if (url.pathname.endsWith('/offline.html') || url.pathname.endsWith('/sw-reset.html')) {
                const shell = await caches.match(request) || await caches.match(url.href);
                return shell || fetch(request);
            }

            try {
                const response = await fetch(request);

                // A cache failure must never turn an otherwise good page into
                // an "offline" experience.
                if (response && response.ok && isOfflinePage(url)) {
                    try {
                        const cache = await caches.open(RUNTIME_CACHE);
                        await cache.put(request, response.clone());
                    } catch (cacheError) {
                        // Ignore: the page still works online.
                    }
                }

                return response;
            } catch (error) {
                // One more real attempt before declaring the device offline.
                try {
                    const retry = await fetch(request);
                    if (retry) return retry;
                } catch (retryError) {}

                const lastPage = await caches.match(request);

                if (lastPage) {
                    return lastPage;
                }

                // Ask the visitor first instead of dumping them on a static
                // offline page forever. Keep the intended URL for Proceed.
                const promptUrl = new URL(BASE + 'offline.html', self.location.origin);
                promptUrl.searchParams.set('from', request.url);
                return Response.redirect(promptUrl.href, 302);
            }
        })());
        return;
    }

    if (STATIC_URLS.includes(url.href)) {
        event.respondWith(
            caches.match(request).then((cachedResponse) => {
                return cachedResponse || fetch(request);
            })
        );
    }
});

// The login page asks us to drop cached session pages on logout.
self.addEventListener('message', (event) => {
    if (event.data && event.data.type === 'clear-private') {
        event.waitUntil(caches.delete(RUNTIME_CACHE));
    }
});

// Receive push notifications from the server
self.addEventListener('push', (event) => {
    let data = {};

    if (event.data) {
        try {
            data = event.data.json();
        } catch (error) {
            data = {
                body: event.data.text()
            };
        }
    }

    const title = data.title || 'NoteSphere';
    const options = {
        body: data.body || 'You have a new notification.',
        icon: BASE + 'assets/icon-512-maskable.png?v=8',
        badge: BASE + 'assets/icon-512-maskable.png?v=8',
        tag: data.tag || 'notesphere-notification',
        data: {
            url: data.url || BASE + 'auth/login.php'
        }
    };

    event.waitUntil(
        self.registration.showNotification(title, options)
    );
});

// Open the relevant NoteSphere page when a notification is clicked
self.addEventListener('notificationclick', (event) => {
    event.notification.close();

    event.waitUntil(
        (async () => {
            const targetUrl = new URL(
                event.notification.data?.url || BASE + 'auth/login.php',
                self.location.origin
            );

            // Only allow navigation within NoteSphere's origin and directory.
            if (
                targetUrl.origin !== self.location.origin ||
                !targetUrl.pathname.startsWith(BASE)
            ) {
                return;
            }

            const windows = await self.clients.matchAll({
                type: 'window',
                includeUncontrolled: true
            });

            for (const client of windows) {
                if ('focus' in client) {
                    await client.focus();

                    if ('navigate' in client) {
                        await client.navigate(targetUrl.href);
                    }

                    return;
                }
            }

            if (self.clients.openWindow) {
                await self.clients.openWindow(targetUrl.href);
            }
        })()
    );
});
