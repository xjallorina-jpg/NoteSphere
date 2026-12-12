/* Saved Offline - tiny shell cache for one page. No private app pages are cached. */
const CACHE = 'notesphere-saved-offline-v1';
const SHELL = [
    'saved_offline.html',
    '../assets/offline-notes.js',
    '../assets/icon-512-maskable.png?v=8'
];

const SHELL_URLS = SHELL.map((path) => new URL(path, self.location.href).href);

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches.open(CACHE)
            .then((cache) => cache.addAll(SHELL))
            .catch(() => {})
            .then(() => self.skipWaiting())
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((keys) => Promise.all(
                keys
                    .filter((key) => key !== CACHE && key.indexOf('notesphere-saved-offline') === 0)
                    .map((key) => caches.delete(key))
            ))
            .then(() => self.clients.claim())
    );
});

self.addEventListener('fetch', (event) => {
    const request = event.request;
    const url = new URL(request.url);

    if (request.method !== 'GET' || url.origin !== self.location.origin) {
        return;
    }

    if (request.mode === 'navigate' && url.pathname.endsWith('/dashboard/saved_offline.html')) {
        event.respondWith(
            fetch(request).catch(() => caches.match('saved_offline.html'))
        );
        return;
    }

    if (SHELL_URLS.includes(url.href)) {
        event.respondWith(
            caches.match(request).then((cached) => cached || fetch(request))
        );
    }
});
