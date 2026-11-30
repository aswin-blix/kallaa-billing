/**
 * The counter's number series and queue, against a real IndexedDB implementation (fake-indexeddb).
 */
import 'fake-indexeddb/auto';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { kvSet, outboxList, outboxPut } from '@/lib/offline/db';
import {
    adoptNumbering,
    fiscalYearCode,
    getNumbering,
    sendOutbox,
    takeNumber,
} from '@/lib/offline/outbox';

const store = () => `store-${Math.random().toString(36).slice(2)}`;
const numbering = { prefix: 'SK1', series: 'A', fiscal_year: '2627', next: 7 };
const at = new Date('2026-11-29T10:00:00+05:30');

describe('bill numbers', () => {
    it('never gives the same number twice, even when asked at the same moment', async () => {
        const id = store();
        await kvSet(`numbering:${id}`, numbering);
        const numbers = await Promise.all(
            Array.from({ length: 40 }, () => takeNumber(id, at)),
        );
        expect(new Set(numbers).size).toBe(40);
        expect(numbers).toContain('SK1A/2627/0007');
        expect((await getNumbering(id))?.next).toBe(47);
    });

    it('starts again at 1 in a new financial year', async () => {
        const id = store();
        await kvSet(`numbering:${id}`, numbering);
        expect(
            await takeNumber(id, new Date('2027-04-01T09:00:00+05:30')),
        ).toBe('SK1A/2728/0001');
        expect(fiscalYearCode(new Date('2027-03-31T12:00:00+05:30'))).toBe(
            '2627',
        );
    });

    it('works out the financial year in IST even when the device clock is in another zone', () => {
        vi.stubEnv('TZ', 'America/New_York');
        try {
            // 31 Mar 20:00 UTC is 1 Apr 01:30 in India (still 31 Mar in New York).
            expect(fiscalYearCode(new Date('2027-03-31T20:00:00Z'))).toBe(
                '2728',
            );
            expect(fiscalYearCode(new Date('2027-03-31T18:00:00Z'))).toBe(
                '2627',
            );
        } finally {
            vi.unstubAllEnvs();
        }
    });

    it('keeps its own higher number while bills are waiting, else follows the server', async () => {
        const id = store();
        await kvSet(`numbering:${id}`, { ...numbering, next: 12 });
        await adoptNumbering(id, numbering, 2);
        expect((await getNumbering(id))?.next).toBe(12);
        await adoptNumbering(id, numbering, 0);
        expect((await getNumbering(id))?.next).toBe(7);
    });
});

describe('sending the queue', () => {
    const entry = (id: string, storeId: string, createdAt: string) => ({
        id,
        storeId,
        createdAt,
        payload: { id },
        number: id,
        total: 1,
    });

    beforeEach(() => vi.stubGlobal('document', { cookie: '' }));
    afterEach(() => vi.unstubAllGlobals());

    it('keeps bills the server could not take and drops the rest', async () => {
        const id = store();
        await outboxPut(entry('a', id, '1'));
        await outboxPut(entry('b', id, '2'));
        await outboxPut(entry('c', id, '3'));
        vi.stubGlobal(
            'fetch',
            vi.fn(
                async () =>
                    new Response(
                        JSON.stringify({
                            results: [
                                { id: 'a', status: 'synced' },
                                { id: 'b', status: 'error', error: 'later' },
                                { id: 'c', status: 'discarded' },
                            ],
                        }),
                        { status: 200 },
                    ),
            ),
        );

        const summary = await sendOutbox('/billing/sync', id);
        expect(summary.sent).toBe(2);
        expect(summary.failed).toBe(1);
        expect(summary.problem).toBe('server');
        expect(summary.discarded.map((r) => r.id)).toEqual(['c']);
        expect((await outboxList(id)).map((e) => e.id)).toEqual(['b']);
    });

    it('drops a bill with a broken id once the server has answered for it', async () => {
        const id = store();
        await outboxPut({ ...entry('a', id, '1'), payload: { id: 42 } });
        await outboxPut(entry('b', id, '2'));
        vi.stubGlobal(
            'fetch',
            vi.fn(
                async () =>
                    new Response(
                        JSON.stringify({
                            results: [
                                {
                                    index: 0,
                                    id: null,
                                    status: 'invalid',
                                    error: 'This bill has no valid id.',
                                },
                                { index: 1, id: 'b', status: 'synced' },
                            ],
                        }),
                        { status: 200 },
                    ),
            ),
        );

        expect((await sendOutbox('/billing/sync', id)).sent).toBe(2);
        expect(await outboxList(id)).toEqual([]);
    });

    it('keeps everything on an expired session or a server error', async () => {
        const id = store();
        await outboxPut(entry('a', id, '1'));
        vi.stubGlobal(
            'fetch',
            vi.fn(async () => new Response('', { status: 419 })),
        );
        expect((await sendOutbox('/billing/sync', id)).needsLogin).toBe(true);
        vi.stubGlobal(
            'fetch',
            vi.fn(async () => new Response('', { status: 503 })),
        );
        expect((await sendOutbox('/billing/sync', id)).problem).toBe('server');
        vi.stubGlobal(
            'fetch',
            vi.fn(async () => new Response('', { status: 403 })),
        );
        expect((await sendOutbox('/billing/sync', id)).problem).toBe(
            'forbidden',
        );
        expect((await outboxList(id)).length).toBe(1);
    });
});
