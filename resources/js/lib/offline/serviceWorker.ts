import { kvDeletePrefix } from '@/lib/offline/db';

/**
 * Registers the service worker that keeps the billing screen working offline (built app only;
 * the Vite dev server serves files differently).
 */
export function registerServiceWorker(): void {
    if (!('serviceWorker' in navigator) || !import.meta.env.PROD) return;
    window.addEventListener('load', () => {
        void navigator.serviceWorker.register('/sw.js').catch(() => undefined);
    });
}

/** Ask the worker to keep a copy of the billing page and every built file this page loaded. */
export async function keepBillingOffline(): Promise<void> {
    if (!('serviceWorker' in navigator) || !import.meta.env.PROD) return;
    const registration = await navigator.serviceWorker.ready.catch(() => null);
    const worker = registration?.active;
    if (!worker) return;
    const assets = performance
        .getEntriesByType('resource')
        .map((entry) => entry.name)
        .filter((name) => name.includes('/build/'));
    // The entry script and styles are in the page itself.
    document
        .querySelectorAll<HTMLScriptElement | HTMLLinkElement>(
            'script[src], link[rel="stylesheet"], link[rel="modulepreload"]',
        )
        .forEach((el) => {
            const url = el instanceof HTMLScriptElement ? el.src : el.href;
            if (url.includes('/build/')) assets.push(url);
        });
    worker.postMessage({ type: 'keep-billing', assets: [...new Set(assets)] });
}

/**
 * Forget what this browser kept for offline billing once nobody is logged in: the cached billing
 * page (it holds the last user's name, store and permissions) and the downloaded catalogue (it holds
 * customers' phones and dues). Bills still waiting to be sent and the counter's number series stay:
 * those sales already happened and must reach the server after the next login.
 */
export async function forgetOfflineData(): Promise<void> {
    try {
        if (typeof caches !== 'undefined') {
            const names = await caches.keys();
            await Promise.all(
                names
                    .filter((name) => name.endsWith('-pages'))
                    .map((name) => caches.delete(name)),
            );
        }
    } catch {
        // Storage blocked: nothing was kept.
    }
    try {
        if (typeof indexedDB !== 'undefined') {
            await kvDeletePrefix('catalogue:');
        }
    } catch {
        // Storage blocked: nothing was kept.
    }
}
