/**
 * A very small IndexedDB wrapper for the billing counter (no library needed).
 *
 *  - kv:     the catalogue, the counter's number series, sync notes (key → value)
 *  - outbox: bills made offline, waiting to be sent (key = bill id)
 */
const DB_NAME = 'kallaa-billing';
const VERSION = 1;

let opening: Promise<IDBDatabase> | null = null;

function open(): Promise<IDBDatabase> {
    opening ??= new Promise((resolve, reject) => {
        const request = indexedDB.open(DB_NAME, VERSION);
        request.onupgradeneeded = () => {
            const db = request.result;
            if (!db.objectStoreNames.contains('kv')) db.createObjectStore('kv');
            if (!db.objectStoreNames.contains('outbox')) {
                const outbox = db.createObjectStore('outbox', {
                    keyPath: 'id',
                });
                outbox.createIndex('store', 'storeId');
            }
        };
        request.onsuccess = () => resolve(request.result);
        request.onerror = () => {
            opening = null;
            reject(request.error);
        };
    });
    return opening;
}

function done<T>(request: IDBRequest<T>): Promise<T> {
    return new Promise((resolve, reject) => {
        request.onsuccess = () => resolve(request.result);
        request.onerror = () => reject(request.error);
    });
}

async function store(
    name: 'kv' | 'outbox',
    mode: IDBTransactionMode,
): Promise<IDBObjectStore> {
    return (await open()).transaction(name, mode).objectStore(name);
}

export async function kvGet<T>(key: string): Promise<T | undefined> {
    return (await done((await store('kv', 'readonly')).get(key))) as
        | T
        | undefined;
}

export async function kvSet(key: string, value: unknown): Promise<void> {
    await done((await store('kv', 'readwrite')).put(value, key));
}

/**
 * Read and change one kv entry in a single readwrite transaction. IndexedDB runs readwrite
 * transactions on the same store one after another, even across tabs, so two tabs can never both
 * read the same value before either writes (e.g. take the same bill number). `change` must not await.
 */
export async function kvUpdate<T, R = T | undefined>(
    key: string,
    change: (current: T | undefined) => { value: T | undefined; result: R },
): Promise<R> {
    const db = await open();
    return new Promise<R>((resolve, reject) => {
        const tx = db.transaction('kv', 'readwrite');
        const kv = tx.objectStore('kv');
        let result: R;
        const request = kv.get(key);
        request.onsuccess = () => {
            const next = change(request.result as T | undefined);
            result = next.result;
            if (next.value !== undefined) kv.put(next.value, key);
        };
        tx.oncomplete = () => resolve(result);
        tx.onerror = () => reject(tx.error);
        tx.onabort = () => reject(tx.error);
    });
}

/** Remove every kv entry whose key starts with this prefix (e.g. "catalogue:"). */
export async function kvDeletePrefix(prefix: string): Promise<void> {
    const kv = await store('kv', 'readwrite');
    const keys = (await done(kv.getAllKeys())) as IDBValidKey[];
    await Promise.all(
        keys
            .filter((k) => typeof k === 'string' && k.startsWith(prefix))
            .map((k) => done(kv.delete(k))),
    );
}

export type OutboxEntry = {
    id: string;
    storeId: string;
    createdAt: string;
    /** What POST billing/sync expects. */
    payload: Record<string, unknown>;
    /** Shown on the counter while waiting. */
    number: string;
    total: number;
};

export async function outboxPut(entry: OutboxEntry): Promise<void> {
    await done((await store('outbox', 'readwrite')).put(entry));
}

export async function outboxDelete(id: string): Promise<void> {
    await done((await store('outbox', 'readwrite')).delete(id));
}

/** Waiting bills of one store, oldest first (they are sent in the order they were made). */
export async function outboxList(storeId: string): Promise<OutboxEntry[]> {
    const index = (await store('outbox', 'readonly')).index('store');
    const rows = (await done(index.getAll(storeId))) as OutboxEntry[];
    return rows.sort((a, b) => a.createdAt.localeCompare(b.createdAt));
}

/** True when the browser can keep data for offline use. */
export function offlineStorageAvailable(): boolean {
    return typeof indexedDB !== 'undefined';
}
