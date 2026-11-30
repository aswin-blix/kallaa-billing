import { BUSINESS_TIME_ZONE } from '@/lib/format';
import type { Numbering } from '@/lib/offline/catalogue';
import { kvGet, kvUpdate, outboxDelete, outboxList } from '@/lib/offline/db';

/**
 * The counter's bill numbers and the queue of bills made offline.
 *
 * Each counter owns its series (SK1A/…), so while offline it carries on numbering by itself.
 * The server keeps the printed number when it can, and says so when it had to change it.
 */

/**
 * Financial-year code, as App\Support\Numbering\FiscalYear::code (April–March, IST dates): 2627.
 * Worked out in IST whatever zone the device's clock is set to.
 */
export function fiscalYearCode(date: Date): string {
    const parts = new Intl.DateTimeFormat('en-US', {
        timeZone: BUSINESS_TIME_ZONE,
        year: 'numeric',
        month: 'numeric',
    }).formatToParts(date);
    const year = Number(parts.find((p) => p.type === 'year')?.value);
    const month = Number(parts.find((p) => p.type === 'month')?.value);
    const start = month >= 4 ? year : year - 1;
    const two = (n: number) => String(n % 100).padStart(2, '0');
    return `${two(start)}${two(start + 1)}`;
}

export function formatNumber(n: Numbering, fy: string, value: number): string {
    return `${n.prefix}${n.series}/${fy}/${String(value).padStart(4, '0')}`;
}

const numberingKey = (storeId: string) => `numbering:${storeId}`;

export async function getNumbering(
    storeId: string,
): Promise<Numbering | undefined> {
    return kvGet<Numbering>(numberingKey(storeId));
}

/**
 * Take the server's view of the series. While bills are still waiting to be sent the counter
 * is ahead of the server, so it keeps the higher number.
 */
export async function adoptNumbering(
    storeId: string,
    server: Numbering | null,
    waiting: number,
): Promise<void> {
    if (!server) return;
    await kvUpdate<Numbering, void>(numberingKey(storeId), (local) => {
        const sameSeries =
            local &&
            local.series === server.series &&
            local.prefix === server.prefix &&
            local.fiscal_year === server.fiscal_year;
        const next =
            sameSeries && waiting > 0
                ? Math.max(local.next, server.next)
                : server.next;
        return { value: { ...server, next }, result: undefined };
    });
}

/** After an online bill: the series continues after its number. */
export async function noteUsedNumber(
    storeId: string,
    number: string,
): Promise<void> {
    const match = /\/(\d{4})\/(\d+)$/.exec(number);
    if (!match) return;
    const used = Number(match[2]);
    await kvUpdate<Numbering, void>(numberingKey(storeId), (local) => ({
        value:
            local && match[1] === local.fiscal_year && used >= local.next
                ? { ...local, next: used + 1 }
                : undefined,
        result: undefined,
    }));
}

/** The next number for an offline bill (a new financial year starts again at 1). */
export async function takeNumber(
    storeId: string,
    at: Date,
): Promise<string | null> {
    const fy = fiscalYearCode(at);
    // One transaction: two tabs billing at the same moment get different numbers.
    return kvUpdate<Numbering, string | null>(
        numberingKey(storeId),
        (local) => {
            if (!local) return { value: undefined, result: null };
            const value = local.fiscal_year === fy ? local.next : 1;
            return {
                value: { ...local, fiscal_year: fy, next: value + 1 },
                result: formatNumber(local, fy, value),
            };
        },
    );
}

export type SyncResult = {
    /** Place of the bill in the batch that was sent. */
    index?: number;
    id: string | null;
    /** error: the server could not take it this time; it stays in the queue. */
    status: 'synced' | 'duplicate' | 'held' | 'invalid' | 'error' | 'discarded';
    number?: string;
    printed_number?: string | null;
    issues?: { code: string; message: string }[];
    error?: string;
};

export type SyncSummary = {
    sent: number;
    held: SyncResult[];
    /** A manager had already discarded these: not saved, dropped from the queue. */
    discarded: SyncResult[];
    renumbered: SyncResult[];
    /** The session ended (logged out / page too old): log in again to send. */
    needsLogin: boolean;
    offline: boolean;
    /**
     * Sending did not work and will be tried again later: forbidden (this login may no longer
     * bill here), busy (too many tries), server (the server failed).
     */
    problem: 'forbidden' | 'busy' | 'server' | null;
    /** Bills the server could not take this time (still waiting). */
    failed: number;
};

function xsrfToken(): string {
    const cookie = document.cookie
        .split('; ')
        .find((c) => c.startsWith('XSRF-TOKEN='));
    return cookie ? decodeURIComponent(cookie.slice('XSRF-TOKEN='.length)) : '';
}

const BATCH = 25;

/**
 * Send waiting bills in the order they were made. Each bill the server has (saved or held) leaves
 * the queue. Only one tab sends at a time; another tab asking meanwhile just skips this round.
 */
export async function sendOutbox(
    url: string,
    storeId: string,
): Promise<SyncSummary> {
    const locks =
        typeof navigator !== 'undefined' ? navigator.locks : undefined;
    if (!locks) return send(url, storeId);
    const sent = await locks.request(
        `kallaa-outbox:${storeId}`,
        { ifAvailable: true },
        (lock) => (lock ? send(url, storeId) : null),
    );
    return sent ?? emptySummary();
}

function emptySummary(): SyncSummary {
    return {
        sent: 0,
        held: [],
        discarded: [],
        renumbered: [],
        needsLogin: false,
        offline: false,
        problem: null,
        failed: 0,
    };
}

async function send(url: string, storeId: string): Promise<SyncSummary> {
    const summary = emptySummary();
    const waiting = await outboxList(storeId);

    for (let i = 0; i < waiting.length; i += BATCH) {
        const batch = waiting.slice(i, i + BATCH);
        let response: Response;
        try {
            response = await fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': xsrfToken(),
                },
                body: JSON.stringify({ sales: batch.map((b) => b.payload) }),
            });
        } catch {
            summary.offline = true;
            return summary;
        }
        if (response.status === 401 || response.status === 419) {
            summary.needsLogin = true;
            return summary;
        }
        if (!response.ok) {
            summary.problem =
                response.status === 403
                    ? 'forbidden'
                    : response.status === 429
                      ? 'busy'
                      : 'server';
            return summary;
        }

        let body: { results?: SyncResult[] };
        try {
            body = (await response.json()) as { results?: SyncResult[] };
        } catch {
            summary.problem = 'server';
            return summary;
        }
        for (const result of body.results ?? []) {
            // Match by place in the batch, so a bill whose payload id is broken ('invalid') still leaves.
            const sentEntry =
                (typeof result.index === 'number'
                    ? batch[result.index]
                    : undefined) ?? batch.find((b) => b.id === result.id);
            if (!sentEntry) continue;
            if (result.status === 'error') {
                summary.failed++;
                continue;
            }
            await outboxDelete(sentEntry.id);
            summary.sent++;
            if (result.status === 'held') summary.held.push(result);
            if (result.status === 'discarded') summary.discarded.push(result);
            if (result.printed_number) summary.renumbered.push(result);
        }
        if (summary.failed > 0) summary.problem = 'server';
    }

    return summary;
}
