import { describe, expect, it } from 'vitest';
import { dec, lineAmount, toText } from './decimal';

// Same rule as App\Support\Money\LineAmount (decision #108).
describe('lineAmount', () => {
    const amount = (qty: string, rate: string, per?: string) =>
        toText(
            lineAmount(
                dec(qty, 3),
                dec(rate, 2),
                per === undefined ? undefined : dec(per, 4),
            ),
        );

    it('rounds a rate for one unit half away from zero, as before', () => {
        expect(amount('1.005', '1.00')).toBe('1.01');
        expect(amount('0.333', '10.05')).toBe('3.35');
    });

    it('bills a whole pack at exactly its price', () => {
        expect(amount('15', '50', '15')).toBe('50.00');
        expect(amount('30', '50', '15')).toBe('100.00');
    });

    it('rounds a loose part of a pack down, never above its share', () => {
        // 5 tablets of a ₹50 strip of 15 = ₹16.666…
        expect(amount('5', '50', '15')).toBe('16.66');
        expect(amount('1', '50', '15')).toBe('3.33');
        expect(amount('7', '126.40', '10')).toBe('88.48');
    });
});
