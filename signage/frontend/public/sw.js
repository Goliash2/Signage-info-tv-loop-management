// Service worker for the kiosk player.
//
// Why a service worker at all: the screen must keep showing content when the
// backend or the network is briefly unavailable, instead of a browser error
// page in a public lobby.
//
// Freshness rules, in order of importance:
//   - index.html      : network first. A stale shell would pin the kiosk to an
//                       old bundle after a redeploy.
//   - /api/playlist   : network first, cached copy only as an outage fallback,
//                       so edits made in the admin appear immediately.
//   - /uploads/*      : cache first. Upload filenames are random and never
//                       reused, so a cached media file is immutable.
//   - hashed assets   : cache first, for the same reason.
//
// The media cache is pruned against the live playlist on every successful
// playlist fetch, so deleted or unpublished content stops occupying disk.

const VERSION = 'v2';
const SHELL_CACHE = 'signage-shell-' + VERSION;
const MEDIA_CACHE = 'signage-media-' + VERSION;

// Hard ceiling in case a playlist fetch has not pruned recently.
const MAX_MEDIA_ENTRIES = 60;

const SHELL_ASSETS = ['./', './index.html'];

self.addEventListener('install', (event) => {
    self.skipWaiting();
    event.waitUntil(
        caches.open(SHELL_CACHE).then((cache) =>
            // Added one by one: cache.addAll() is atomic, so a single missing
            // file used to abort the whole install and the worker never
            // activated at all.
            Promise.all(
                SHELL_ASSETS.map((asset) =>
                    cache.add(asset).catch((err) => {
                        console.warn('[sw] could not precache', asset, err);
                    })
                )
            )
        )
    );
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches.keys()
            .then((names) =>
                Promise.all(
                    names
                        .filter((name) => name !== SHELL_CACHE && name !== MEDIA_CACHE)
                        .map((name) => caches.delete(name))
                )
            )
            .then(() => self.clients.claim())
    );
});

/**
 * Drop every cached media file that the current playlist no longer references.
 */
async function pruneMediaCache(playlist) {
    try {
        const cache = await caches.open(MEDIA_CACHE);
        const keys = await cache.keys();

        const wanted = new Set(
            (Array.isArray(playlist) ? playlist : [])
                .map((item) => item && item.url)
                .filter(Boolean)
                .map((url) => new URL(url, self.location.origin).pathname)
        );

        let removed = 0;
        for (const request of keys) {
            const path = new URL(request.url).pathname;
            if (!wanted.has(path)) {
                await cache.delete(request);
                removed++;
            }
        }

        if (removed > 0) {
            console.log('[sw] pruned ' + removed + ' stale media file(s)');
        }
    } catch (err) {
        console.warn('[sw] media prune failed', err);
    }
}

/**
 * Safety net: keep the media cache from growing without bound even if the
 * playlist endpoint has been unreachable for a long time.
 */
async function enforceMediaLimit() {
    const cache = await caches.open(MEDIA_CACHE);
    const keys = await cache.keys();
    if (keys.length <= MAX_MEDIA_ENTRIES) return;

    // Oldest insertions first.
    for (const request of keys.slice(0, keys.length - MAX_MEDIA_ENTRIES)) {
        await cache.delete(request);
    }
}

function isPlaylistRequest(url) {
    return url.pathname.includes('/api/playlist');
}

function isMediaRequest(url) {
    return url.pathname.includes('/uploads/');
}

function isShellRequest(request, url) {
    return request.mode === 'navigate' || url.pathname.endsWith('/index.html');
}

self.addEventListener('fetch', (event) => {
    const request = event.request;

    // Never interfere with anything that changes server state.
    if (request.method !== 'GET') return;

    const url = new URL(request.url);
    if (url.origin !== self.location.origin) return;

    // The admin interface must never be served from cache.
    if (url.pathname.startsWith('/admin')) return;

    // --- App shell: network first ------------------------------------------
    if (isShellRequest(request, url)) {
        event.respondWith(
            fetch(request)
                .then((response) => {
                    if (response.ok) {
                        const clone = response.clone();
                        caches.open(SHELL_CACHE).then((cache) => cache.put(request, clone));
                    }
                    return response;
                })
                .catch(() =>
                    caches.match(request).then(
                        (cached) => cached || caches.match('./index.html')
                    )
                )
        );
        return;
    }

    // --- Playlist: network first, and prune media on success ---------------
    if (isPlaylistRequest(url)) {
        event.respondWith(
            fetch(request)
                .then((response) => {
                    if (response.ok) {
                        const forCache = response.clone();
                        const forPrune = response.clone();

                        event.waitUntil(
                            caches.open(SHELL_CACHE)
                                // Keyed by URL rather than by the Request: the
                                // player asks for the playlist with
                                // cache: 'no-store', and storing that Request
                                // object as a cache key is needlessly subtle.
                                .then((cache) => cache.put(request.url, forCache))
                                .then(() => forPrune.json())
                                .then((playlist) => pruneMediaCache(playlist))
                                .catch((err) => console.warn('[sw] playlist post-processing failed', err))
                        );
                    }
                    return response;
                })
                .catch(() => caches.match(request))
        );
        return;
    }

    // --- Media: cache first (filenames are immutable) ----------------------
    if (isMediaRequest(url)) {
        event.respondWith(
            caches.match(request).then((cached) => {
                if (cached) return cached;

                return fetch(request).then((response) => {
                    // Do not cache partial (range) responses: a 206 stored under
                    // this key would later be replayed as if it were complete.
                    if (response.ok && response.status === 200) {
                        const clone = response.clone();
                        event.waitUntil(
                            caches.open(MEDIA_CACHE)
                                .then((cache) => cache.put(request, clone))
                                .then(() => enforceMediaLimit())
                                .catch((err) => console.warn('[sw] media cache failed', err))
                        );
                    }
                    return response;
                });
            })
        );
        return;
    }

    // --- Hashed build assets and everything else: cache first, then network -
    event.respondWith(
        caches.match(request).then((cached) => {
            if (cached) return cached;

            return fetch(request).then((response) => {
                if (response.ok && response.status === 200) {
                    const clone = response.clone();
                    caches.open(SHELL_CACHE).then((cache) => cache.put(request, clone));
                }
                return response;
            });
        })
    );
});
