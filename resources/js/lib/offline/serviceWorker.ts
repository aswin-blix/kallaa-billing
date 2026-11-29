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
