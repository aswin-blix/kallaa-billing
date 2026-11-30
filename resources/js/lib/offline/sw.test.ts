import { describe, expect, it } from 'vitest';
import swSource from '../../../../public/sw.js?raw';

/** Runs public/sw.js against an in-memory CacheStorage and a fake network. */
const ORIGIN = 'http://kallaa.test';
const href = (r: RequestInfo | URL): string =>
    typeof r === 'string'
        ? new URL(r, ORIGIN).href
        : r instanceof URL
          ? r.href
          : r.url;

class FakeCache {
    entries = new Map<string, Response>();
    async match(r: RequestInfo | URL) {
        return this.entries.get(href(r))?.clone();
    }
    async put(r: RequestInfo | URL, response: Response) {
        this.entries.set(href(r), response);
    }
    async delete(r: RequestInfo | URL) {
        return this.entries.delete(href(r));
    }
    async keys() {
        return [...this.entries.keys()].map((u) => new Request(u));
    }
    async addAll() {}
}

class FakeCaches {
    stores = new Map<string, FakeCache>();
    async open(name: string) {
        if (!this.stores.has(name)) this.stores.set(name, new FakeCache());
        return this.stores.get(name)!;
    }
    async keys() {
        return [...this.stores.keys()];
    }
    async delete(name: string) {
        return this.stores.delete(name);
    }
    async match(r: RequestInfo | URL, options?: { cacheName?: string }) {
        return options?.cacheName
            ? this.stores.get(options.cacheName)?.match(r)
            : undefined;
    }
}

function page(body: string, path: string): Response {
    const response = new Response(body, { status: 200 });
    Object.defineProperty(response, 'url', { value: ORIGIN + path });
    return response;
}

function startWorker(caches: FakeCaches, network: (url: string) => Response) {
    const listeners: Record<string, (event: unknown) => void> = {};
    const self = {
        location: { origin: ORIGIN },
        addEventListener: (type: string, fn: (event: unknown) => void) =>
            (listeners[type] = fn),
        skipWaiting: () => undefined,
        clients: { claim: async () => undefined },
    };
    const fetch = async (r: RequestInfo | URL) => network(href(r));
    // Runs our own public/sw.js with fake globals; there is no other way to load a classic worker script here.
    // oxlint-disable-next-line typescript/no-implied-eval
    new Function('self', 'caches', 'fetch', swSource)(self, caches, fetch);

    return async (type: string, data?: unknown) => {
        const waits: Promise<unknown>[] = [];
        listeners[type]({
            data,
            waitUntil: (p: Promise<unknown>) => waits.push(p),
        });
        await Promise.all(waits);
    };
}

const text = async (r: Response | undefined) => (r ? r.text() : undefined);

describe('service worker caches', () => {
    it('keeps the saved billing page and its files when a new worker takes over', async () => {
        const caches = new FakeCaches();
        await (
            await caches.open('kallaa-v2-pages')
        ).put('/billing', page('old page', '/billing'));
        await (
            await caches.open('kallaa-v2-assets')
        ).put('/build/assets/app-OLD.js', new Response('js'));
        const send = startWorker(caches, () => {
            throw new TypeError('offline');
        });

        await send('activate');

        expect((await caches.keys()).sort()).toEqual([
            'kallaa-assets',
            'kallaa-pages',
        ]);
        expect(
            await text(
                await caches.match('/billing', { cacheName: 'kallaa-pages' }),
            ),
        ).toBe('old page');
        expect(
            await (
                await caches.open('kallaa-assets')
            ).match('/build/assets/app-OLD.js'),
        ).toBeDefined();
    });

    it('drops files of older builds once a fresh billing page is saved', async () => {
        const caches = new FakeCaches();
        const assets = await caches.open('kallaa-assets');
        await assets.put('/build/assets/app-OLD.js', new Response('old'));
        await assets.put('/build/assets/app-NEW.js', new Response('new'));
        await assets.put('/build/assets/app-NEW.css', new Response('css'));
        await assets.put('/favicon.svg', new Response('icon'));
        const send = startWorker(caches, (url) => {
            if (url.endsWith('/billing')) return page('new page', '/billing');
            if (url.endsWith('/build/manifest.json'))
                return new Response(
                    JSON.stringify({
                        'resources/js/app.ts': {
                            file: 'assets/app-NEW.js',
                            css: ['assets/app-NEW.css'],
                        },
                    }),
                );
            throw new TypeError(`unexpected ${url}`);
        });

        await send('message', { type: 'keep-billing', assets: [] });

        const kept = (await assets.keys())
            .map((r) => new URL(r.url).pathname)
            .sort();
        expect(kept).toEqual([
            '/build/assets/app-NEW.css',
            '/build/assets/app-NEW.js',
            '/favicon.svg',
        ]);
        expect(
            await text(
                await caches.match('/billing', { cacheName: 'kallaa-pages' }),
            ),
        ).toBe('new page');
    });
});
