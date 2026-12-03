import { describe, expect, it } from 'vitest';
import { lineShare, returnable, returnPreview } from './returns';

describe('lineShare', () => {
    it('takes the share in proportion to the quantity', () => {
        expect(lineShare('100.00', '0.00', '1.000', '3.000')).toBe('33.33');
    });

    it('the last return takes exactly what is left', () => {
        expect(lineShare('100.00', '66.67', '3.000', '3.000')).toBe('33.33');
        expect(lineShare('100.00', '33.33', '2.000', '3.000')).toBe('33.34');
    });

    it('free goods after the paid quantity carry no value', () => {
        expect(lineShare('90.00', '90.00', '11.000', '10.000')).toBe('0.00');
    });
});

describe('returnPreview', () => {
    const line = (
        qty: string,
        extra: Partial<Record<string, string>> = {},
    ) => ({
        base: '2.000',
        limit: '2.000',
        returned_qty: '0.000',
        line_total: '105.50',
        returned_total: '0.00',
        qty,
        ...extra,
    });

    it('rounds to the rupee and pays back what was already paid', () => {
        const p = returnPreview(
            [line('1')],
            {
                grand_total: '106.00',
                returned_amount: '0.00',
                balance_due: '0.00',
            },
            true,
        );
        expect(p.lines).toEqual(['52.75']);
        expect(p.grand).toBe('53.00');
        expect(p.roundOff).toBe('0.25');
        expect(p.dueReduced).toBe('0.00');
        expect(p.refund).toBe('53.00');
    });

    it('takes it off what is owed first', () => {
        const p = returnPreview(
            [line('1')],
            {
                grand_total: '106.00',
                returned_amount: '0.00',
                balance_due: '40.00',
            },
            true,
        );
        expect(p.dueReduced).toBe('40.00');
        expect(p.refund).toBe('13.00');
    });

    it('bringing everything back takes what is left of the bill', () => {
        const p = returnPreview(
            [line('1', { returned_qty: '1.000', returned_total: '52.75' })],
            {
                grand_total: '106.00',
                returned_amount: '53.00',
                balance_due: '0.00',
            },
            true,
        );
        expect(p.grand).toBe('53.00');
    });

    it('flags more than can come back', () => {
        const p = returnPreview(
            [line('3')],
            {
                grand_total: '106.00',
                returned_amount: '0.00',
                balance_due: '0.00',
            },
            true,
        );
        expect(p.tooMany).toBe(true);
    });

    it('returnable never goes below zero', () => {
        expect(returnable('2.000', '2.000')).toBe('0.000');
        expect(returnable('2.500', '1.000')).toBe('1.500');
    });
});
