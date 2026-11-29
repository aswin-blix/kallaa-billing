/**
 * The browser's bill and purchase maths must give the server's answers to the paisa.
 * tests/fixtures/calculator-parity.json is made by the PHP calculators (tests/Unit/CalculatorParityTest.php).
 */
import { describe, expect, it } from 'vitest';
import fixture from '../../../tests/fixtures/calculator-parity.json';
import { dec, round, roundNumber, toNumber } from '@/lib/decimal';
import { calculatePurchase } from '@/lib/purchase';
import { calculateSale } from '@/lib/sale';

type Expected = {
    lines: Record<string, string>[];
    totals: Record<string, string>;
};

/** Compare the browser's numbers with the server's strings for the keys the server returns. */
function same(
    actual: { lines: object[]; totals: object },
    expected: Expected,
): void {
    const pick = (o: object, keys: string[]) =>
        Object.fromEntries(
            keys.map((k) => [k, (o as Record<string, number>)[k]]),
        );
    const lineKeys = Object.keys(expected.lines[0] ?? {});
    const totalKeys = Object.keys(expected.totals);
    expect({
        lines: actual.lines.map((l) => pick(l, lineKeys)),
        totals: pick(actual.totals, totalKeys),
    }).toEqual({
        lines: expected.lines.map((l) =>
            Object.fromEntries(
                Object.entries(l).map(([k, v]) => [k, Number(v)]),
            ),
        ),
        totals: Object.fromEntries(
            Object.entries(expected.totals).map(([k, v]) => [k, Number(v)]),
        ),
    });
}

describe('decimal maths', () => {
    it('rounds like bcround, without float surprises', () => {
        expect(roundNumber(1.005)).toBe(1.01);
        expect(roundNumber(71.225)).toBe(71.23);
        expect(roundNumber(-2.5, 0)).toBe(-3);
        expect(toNumber(round(dec('0.125', 3), 2))).toBe(0.13);
        expect(toNumber(dec('abc', 2))).toBe(0);
    });
});

describe('sale calculator matches the server', () => {
    it.each(fixture.sales.map((c, i) => [i, c] as const))('case %i', (_, c) => {
        same(
            calculateSale(c.input.lines, {
                billDiscount: c.input.billDiscount,
                isTaxInvoice: c.input.isTaxInvoice,
                isInterstate: c.input.isInterstate,
            }),
            c.expected as Expected,
        );
    });
});

describe('purchase calculator matches the server', () => {
    it.each(fixture.purchases.map((c, i) => [i, c] as const))(
        'case %i',
        (_, c) => {
            same(
                calculatePurchase(c.input.lines, {
                    pricesIncludeTax: c.input.pricesIncludeTax,
                    isInterstate: c.input.isInterstate,
                    otherCharges: c.input.otherCharges,
                    claimsInputTax: c.input.claimsInputTax,
                }),
                c.expected as Expected,
            );
        },
    );
});
