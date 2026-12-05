import { describe, expect, it } from 'vitest';
import { capBatchRates, coverMrp, nextBatch, soldBatchText } from './batches';
import type { Batch } from './batches';

// As the server sends them: "no batch" first, then nearest expiry. B1 expired and is not sent.
const batches: Batch[] = [
    { batch_no: 'B2', expiry_date: '2027-01-31', mrp: '28.00', qty: '4.000' },
    { batch_no: 'B3', expiry_date: '2027-12-31', mrp: '30.00', qty: '10.000' },
];

describe('coverMrp', () => {
    it('is the lowest MRP among the batches that cover the quantity', () => {
        expect(coverMrp(batches, 0, 2)).toBe('28.00');
        expect(coverMrp(batches, 0, 6)).toBe('28.00');
        expect(coverMrp(batches, 3, 3)).toBe('28.00');
        expect(coverMrp(batches, 4, 3)).toBe('30.00');
    });

    it('is null when no batch has an MRP', () => {
        expect(
            coverMrp(
                [{ batch_no: null, expiry_date: null, mrp: null, qty: '5' }],
                0,
                2,
            ),
        ).toBeNull();
    });
});

describe('nextBatch', () => {
    it('is the batch the next unit comes from', () => {
        expect(nextBatch(batches)?.batch_no).toBe('B2');
        expect(nextBatch(batches, 4)?.batch_no).toBe('B3');
        expect(nextBatch(batches, 14)).toBeNull();
        expect(nextBatch(undefined)).toBeNull();
    });
});

describe('capBatchRates', () => {
    const item = { id: 'dolo', track_batches: true, batches };
    const line = (qty: string, rate: string) =>
        ({ item, qty, rate }) as {
            item: typeof item;
            qty: string;
            rate: string;
            auto?: string;
        };

    it('brings a line down to the batch MRP and back up when fewer are sold', () => {
        const lines = [line('2', '30')];
        capBatchRates(lines, () => '30');
        expect(lines[0].rate).toBe('28');

        lines[0].qty = '20';
        capBatchRates(lines, () => '30');
        expect(lines[0].rate).toBe('28');

        // A second line of the same item starts where the first stopped.
        const two = [line('4', '30'), line('3', '30')];
        capBatchRates(two, () => '30');
        expect(two.map((l) => l.rate)).toEqual(['28', '30']);
        two[0].qty = '3';
        capBatchRates(two, () => '30');
        expect(two.map((l) => l.rate)).toEqual(['28', '28']);
        two[0].qty = '5';
        capBatchRates(two, () => '30');
        expect(two.map((l) => l.rate)).toEqual(['28', '30']);
    });

    it('leaves a lower typed rate alone but never lets it pass the MRP', () => {
        const lines = [line('2', '25')];
        capBatchRates(lines, () => '30');
        expect(lines[0].rate).toBe('25');
        lines[0].rate = '29';
        capBatchRates(lines, () => '30');
        expect(lines[0].rate).toBe('28');
    });

    it('takes the MRP from the batches a line already left from (a bill from a challan)', () => {
        const fromChallan = [
            {
                ...line('3', '30'),
                batches: [
                    {
                        batch_no: 'B9',
                        expiry_date: '2027-06-30',
                        mrp: '26.00',
                        qty: '3.000',
                    },
                ],
            },
            line('2', '30'),
        ];
        capBatchRates(fromChallan, () => '30');
        // The challan line doesn't use up the shelf's batches: the next line starts at B2 (MRP 28).
        expect(fromChallan.map((l) => l.rate)).toEqual(['26', '28']);
    });

    it('does nothing for items without batches', () => {
        const lines = [{ item: { id: 'rice' }, qty: '2', rate: '60' }];
        capBatchRates(lines, () => '60');
        expect(lines[0].rate).toBe('60');
    });
});

describe('soldBatchText', () => {
    const t = (k: string) => k;
    it('names the batch and expiry, with quantities when a line spans batches', () => {
        expect(soldBatchText([], t)).toBe('');
        expect(
            soldBatchText(
                [{ batch_no: 'B2', expiry_date: '2027-01-31', qty: '4.000' }],
                t,
            ),
        ).toBe('Batch B2 · Exp 01/27');
        expect(
            soldBatchText(
                [
                    { batch_no: 'B2', expiry_date: '2027-01-31', qty: '4.000' },
                    { batch_no: 'B3', expiry_date: null, qty: '2.500' },
                ],
                t,
            ),
        ).toBe('Batch B2 · Exp 01/27 ×4, B3 ×2.5');
    });
});

describe('prices to 6 decimals', () => {
    // A ₹50 strip of 15 kept in tablets: the MRP is 3.333333 a tablet.
    const strip: Batch[] = [
        {
            batch_no: 'AX1',
            expiry_date: '2027-12-31',
            mrp: '3.333333',
            qty: '150.000',
        },
    ];

    it('keeps the tablet MRP exact', () => {
        expect(coverMrp(strip, 0, 15)).toBe('3.333333');
    });

    it('brings a rate a millionth above the MRP down to it', () => {
        const lines = [
            {
                item: { id: 'p', track_batches: true, batches: strip },
                qty: '1',
                rate: '3.333334',
            },
        ];
        capBatchRates(lines, () => '3.333333');
        expect(lines[0].rate).toBe('3.333333');
    });
});
