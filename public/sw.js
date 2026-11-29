/*
 * Kallaa Billing service worker: keeps the billing screen usable without internet.
 *
 *  - /billing (the page):  network first; the last good copy is used when offline.
 *  - /build/* (JS, CSS):   cache first. File names change with every build, so a cached
 *                          file never goes stale; old builds are dropped when the worker updates.
 *  - other pages offline:  a small page that points to the billing screen.
 *  - everything else (catalogue, sync, Inertia requests): straight to the network, never cached.
 *    The catalogue and waiting bills live in IndexedDB, not here.
 */
const VERSION = 'kallaa-v2';
const PAGES = `${VERSION}-pages`;
const ASSETS = `${VERSION}-assets`;
const BILLING = '/billing';

self.addEventListener('install', (event) => {
    event.waitUntil(
        caches
            .open(ASSETS)
            .then((cache) =>
                cache
                    .addAll(['/favicon.svg', '/manifest.webmanifest'])
                    .catch(() => undefined),
            ),
    );
    self.skipWaiting();
});

self.addEventListener('activate', (event) => {
    event.waitUntil(
        caches
            .keys()
            .then((keys) =>
                Promise.all(
                    keys
                        .filter((k) => !k.startsWith(VERSION))
                        .map((k) => caches.delete(k)),
                ),
            )
            .then(() => self.clients.claim()),
    );
});

/** Save the billing page, unless the server sent the login page instead (logged out). */
async function rememberBilling(response) {
    if (
        !response.ok ||
        response.redirected ||
        new URL(response.url).pathname !== BILLING
    )
        return;
    const cache = await caches.open(PAGES);
    await cache.put(BILLING, response);
}

const offlinePage = () =>
    new Response(
        `<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Offline · Kallaa Billing</title>
<style>body{font:16px/1.5 system-ui,sans-serif;background:#f4f1ea;color:#13241b;display:grid;place-items:center;min-height:100vh;margin:0}
main{max-width:26rem;padding:2rem;text-align:center}a{display:inline-block;margin-top:1rem;padding:.7rem 1.2rem;border-radius:.6rem;background:#1f5c3a;color:#fff;text-decoration:none;font-weight:600}</style></head>
<body><main><h1>You are offline</h1><p>This page needs the internet. The billing counter keeps working: bills are saved here and sent when the connection is back.</p>
<p lang="ta">இணைய இணைப்பு இல்லை. பில்லிங் தொடர்ந்து வேலை செய்யும்.</p><a href="${BILLING}">Open billing</a></main></body></html>`,
        { headers: { 'Content-Type': 'text/html; charset=utf-8' } },
    );

self.addEventListener('fetch', (event) => {
    const request = event.request;
    if (request.method !== 'GET') return;
    const url = new URL(request.url);
    if (url.origin !== self.location.origin) return;

    // Built JS / CSS / fonts, plus the icon and manifest: cache first.
    if (
        url.pathname.startsWith('/build/') ||
        [
            '/favicon.svg',
            '/favicon.ico',
            '/manifest.webmanifest',
            '/apple-touch-icon.png',
        ].includes(url.pathname)
    ) {
        event.respondWith(
            caches.open(ASSETS).then(async (cache) => {
                const hit = await cache.match(request);
                if (hit) return hit;
                const response = await fetch(request);
                if (response.ok) cache.put(request, response.clone());
                return response;
            }),
        );
        return;
    }

    // Full page loads.
    if (request.mode === 'navigate') {
        if (url.pathname === BILLING) {
            event.respondWith(
                fetch(request)
                    .then((response) => {
                        event.waitUntil(rememberBilling(response.clone()));
                        return response;
                    })
                    .catch(
                        async () =>
                            (await caches.match(BILLING, {
                                cacheName: PAGES,
                            })) ?? offlinePage(),
                    ),
            );
        } else {
            event.respondWith(fetch(request).catch(offlinePage));
        }
    }
});

/**
 * The billing screen asks the worker to keep a copy of itself and of the files it loaded
 * (it may have been opened with an in-app link, which the worker never sees as a page load).
 */
self.addEventListener('message', (event) => {
    const data = event.data || {};
    if (data.type !== 'keep-billing') return;
    event.waitUntil(
        (async () => {
            try {
                const response = await fetch(BILLING, {
                    credentials: 'include',
                    headers: { Accept: 'text/html' },
                });
                await rememberBilling(response);
            } catch {
                // Offline right now: the last copy stays.
            }
            const assets = await caches.open(ASSETS);
            const files = (data.assets || []).filter((u) => {
                try {
                    return new URL(u).pathname.startsWith('/build/');
                } catch {
                    return false;
                }
            });
            await Promise.all(
                files.map(async (u) => {
                    if (await assets.match(u)) return;
                    try {
                        const response = await fetch(u);
                        if (response.ok) await assets.put(u, response);
                    } catch {
                        // skip
                    }
                }),
            );
        })(),
    );
});
