import { computed, onBeforeUnmount, onMounted, ref, shallowRef } from 'vue';
import type { Ref } from 'vue';
import {
    cachedCatalogue,
    deductStock,
    downloadCatalogue,
} from '@/lib/offline/catalogue';
import type { Catalogue } from '@/lib/offline/catalogue';
import {
    offlineStorageAvailable,
    outboxList,
    outboxPut,
} from '@/lib/offline/db';
import type { OutboxEntry } from '@/lib/offline/db';
import {
    adoptNumbering,
    noteUsedNumber,
    sendOutbox,
    takeNumber,
} from '@/lib/offline/outbox';
import type { SyncSummary } from '@/lib/offline/outbox';
import { forgetOfflineData } from '@/lib/offline/serviceWorker';

const SYNC_EVERY_MS = 20_000;
const REFRESH_AFTER_MS = 15 * 60_000;
/** After a failed send, wait longer each time (20 s, 40 s, … up to 5 minutes). */
const MAX_BACKOFF_MS = 5 * 60_000;

/**
 * Offline state for the billing counter: the local catalogue, the queue of bills waiting to be
 * sent, and whether bills should go through the queue (offline, server unreachable, or older
 * bills still waiting — they must reach the server first, in order).
 */
export function useOfflineBilling(
    storeId: Ref<string>,
    urls: { catalogue: string; sync: string },
) {
    const supported = offlineStorageAvailable();
    const online = ref(
        typeof navigator === 'undefined' ? true : navigator.onLine,
    );
    const reachable = ref(true);
    const catalogue = shallowRef<Catalogue | null>(null);
    const catalogueAt = ref<Date | null>(null);
    const waiting = ref<OutboxEntry[]>([]);
    const syncing = ref(false);
    const lastSync = ref<SyncSummary | null>(null);
    const needsLogin = ref(false);
    let timer: ReturnType<typeof setInterval> | undefined;
    let failures = 0;
    let retryAt = 0;

    const useQueue = computed(
        () =>
            supported &&
            (!online.value || !reachable.value || waiting.value.length > 0),
    );

    async function loadWaiting(): Promise<void> {
        if (supported) waiting.value = await outboxList(storeId.value);
    }

    async function refresh(): Promise<void> {
        if (!supported || !online.value) return;
        try {
            const fresh = await downloadCatalogue(
                urls.catalogue,
                storeId.value,
            );
            await loadWaiting();
            await adoptNumbering(
                storeId.value,
                fresh.numbering,
                waiting.value.length,
            );
            catalogue.value = fresh;
            catalogueAt.value = new Date(fresh.downloadedAt ?? fresh.version);
            reachable.value = true;
        } catch {
            reachable.value = false;
        }
    }

    /** Send waiting bills. Automatic tries wait after a failure; a tap on the status sends now. */
    async function sync(force = false): Promise<void> {
        if (!supported || syncing.value || !online.value) return;
        if (!force && Date.now() < retryAt) return;
        await loadWaiting();
        if (!waiting.value.length) return;
        syncing.value = true;
        try {
            const summary = await sendOutbox(urls.sync, storeId.value);
            lastSync.value = summary;
            needsLogin.value = summary.needsLogin;
            // The session is gone: the cached page and customer list belong to a logged-out user.
            if (summary.needsLogin) await forgetOfflineData();
            reachable.value = !summary.offline;
            if (summary.problem) {
                failures++;
                retryAt =
                    Date.now() +
                    Math.min(SYNC_EVERY_MS * 2 ** failures, MAX_BACKOFF_MS);
            } else {
                failures = 0;
                retryAt = 0;
            }
            await loadWaiting();
            if (summary.sent > 0) await refresh();
        } finally {
            syncing.value = false;
        }
    }

    /** Put a bill in the queue; it is sent straight away when the server can be reached. */
    async function queue(
        entry: OutboxEntry,
        lines: { id: string; qty: number }[],
    ): Promise<void> {
        await outboxPut(entry);
        await deductStock(storeId.value, lines);
        catalogue.value =
            (await cachedCatalogue(storeId.value)) ?? catalogue.value;
        await loadWaiting();
        void sync();
    }

    const nextNumber = (at: Date) => takeNumber(storeId.value, at);
    const noteOnlineNumber = (number: string) =>
        noteUsedNumber(storeId.value, number);
    const markUnreachable = () => (reachable.value = false);

    function goOnline(): void {
        online.value = true;
        void sync(true).then(() => (catalogueAt.value ? undefined : refresh()));
    }
    function goOffline(): void {
        online.value = false;
    }

    onMounted(async () => {
        if (!supported) return;
        window.addEventListener('online', goOnline);
        window.addEventListener('offline', goOffline);
        const cached = await cachedCatalogue(storeId.value);
        if (cached) {
            catalogue.value = cached;
            catalogueAt.value = new Date(cached.downloadedAt ?? cached.version);
        }
        await loadWaiting();
        await sync();
        await refresh();
        timer = setInterval(() => {
            if (waiting.value.length) void sync();
            else if (
                !catalogueAt.value ||
                Date.now() - catalogueAt.value.getTime() > REFRESH_AFTER_MS
            )
                void refresh();
        }, SYNC_EVERY_MS);
    });

    onBeforeUnmount(() => {
        window.removeEventListener('online', goOnline);
        window.removeEventListener('offline', goOffline);
        clearInterval(timer);
    });

    return {
        supported,
        online,
        reachable,
        catalogue,
        catalogueAt,
        waiting,
        syncing,
        lastSync,
        needsLogin,
        useQueue,
        queue,
        sync,
        refresh,
        nextNumber,
        noteOnlineNumber,
        markUnreachable,
    };
}
