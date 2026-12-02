import { describe, expect, it } from 'vitest';
import fixture from '../../../tests/fixtures/price-list-parity.json';
import { toText, dec } from './decimal';
import { listPrice, priceFor, reprice } from './priceList';

/** Same examples as tests/Unit/PriceListParityTest.php: the screen and the server agree to the paisa. */
describe('price lists', () => {
    it.each(fixture.cases.map((c, i) => [i, c] as const))(
        'case %i gives the server rate',
        (_i, c) => {
            expect(listPrice(c.storePrice, c.discountPct, c.fixed)).toBe(
                c.expected,
            );
        },
    );

    it('uses the fixed rate for an item, the rule for the rest', () => {
        const list = {
            id: 'l',
            name: 'Wholesale',
            discount_pct: '10.00',
            prices: { a: '80.00' },
        };
        expect(priceFor(list, 'a', '100')).toBe('80.00');
        expect(priceFor(list, 'b', '100')).toBe('90.00');
    });

    it('gives the selling price without a list, and reads an empty map sent as []', () => {
        expect(priceFor(null, 'a', '42.5')).toBe('42.50');
        expect(
            priceFor(
                { id: 'l', name: 'Dealer', discount_pct: '0.00', prices: [] },
                'a',
                '42.5',
            ),
        ).toBe('42.50');
    });

    it('writes decimals as fixed text', () => {
        expect(toText(dec('-0.005', 3), 2)).toBe('-0.01');
        expect(toText(dec('7', 0), 0)).toBe('7');
        expect(toText(dec('0.4', 2))).toBe('0.40');
    });
});

describe('changing the customer', () => {
    const wholesale = {
        id: 'w',
        name: 'Wholesale',
        discount_pct: '10.00',
        prices: { oil: '180.00' },
    };
    const line = (id: string, price: string, rate: string) => ({
        item: { id, price },
        rate,
    });

    it('moves lines to the new rates and back, leaving typed rates alone', () => {
        const lines = [
            line('rice', '50', '50'),
            line('oil', '199', '199'),
            line('dal', '120', '99'),
        ];
        reprice(lines, null, wholesale);
        expect(lines.map((l) => l.rate)).toEqual(['45', '180', '99']);
        reprice(lines, wholesale, null);
        expect(lines.map((l) => l.rate)).toEqual(['50', '199', '99']);
    });
});
