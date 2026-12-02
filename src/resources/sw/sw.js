/* The service worker (issue #63), a template: the footy:service-worker plugin in vite.config.ts fills in the build
   version and the precache list and writes it to public/build/sw.js, which nginx serves uncached with
   Service-Worker-Allowed: / (registered by resources/js/pwa/register.ts with scope /).

   Its only job: when a navigation fails for lack of network, it shows the offline screen (/build/offline.html, stored
   on install with its two fonts). It never writes to the cache after install, never caches app code, game state or
   answers, and never answers an /api, /sanctum, /broadcasting, /up, /auth or /app (Reverb) request or a non-GET
   request: those always go to the network. A server answer (a 503 maintenance page, a 500, a redirect) always passes
   through: only a failed fetch shows the offline screen. */

const VERSION = '__VERSION__';
const CACHE = `footy-app-${VERSION}`;
const PRECACHE = __PRECACHE__;
const OFFLINE = '/build/offline.html';
// The paths the SPA catch-all leaves to Laravel (routes/web.php), the Google sign-in routes and Reverb's /app/.
const NETWORK_ONLY = /^\/(api(\/|$)|sanctum\/|broadcasting\/|up$|auth\/|app\/)/;

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches
            .open(CACHE)
            .then((cache) => cache.addAll(PRECACHE.map((url) => new Request(url, { cache: 'reload' }))))
            .then(() => self.skipWaiting()),
    );
});

// The worker holds no app code, so the new one may take over open pages at once: they keep loading from the network.
self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches
            .keys()
            .then((names) => Promise.all(names.filter((name) => name !== CACHE).map((name) => caches.delete(name))))
            .then(() => self.clients.claim()),
    );
});

self.addEventListener('fetch', (event) => {
    const request = event.request;
    if (request.method !== 'GET') return;
    const url = new URL(request.url);
    if (url.origin !== self.location.origin || NETWORK_ONLY.test(url.pathname)) return;

    if (request.mode === 'navigate') {
        // fetch() rejects only when the network fails; every server answer is passed on as it is.
        event.respondWith(fetch(request).catch(() => caches.match(OFFLINE, { cacheName: CACHE }).then((cached) => cached || Response.error())));
        return;
    }

    if (PRECACHE.includes(url.pathname)) {
        event.respondWith(caches.match(url.pathname, { cacheName: CACHE }).then((cached) => cached || fetch(request)));
    }
});
