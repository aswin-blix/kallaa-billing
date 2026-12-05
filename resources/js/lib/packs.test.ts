import { describe, expect, it } from 'vitest';
import { factorOf, inStockUnits, packLabel } from './packs';

// Same steps as App\Support\Stock\PackQty (decision #111).
describe('packs', () => {
    it('counts a line typed in packs in stock units', () => {
        expect(inStockUnits('2', '15')).toBe('30');
        expect(inStockUnits('2.4', '15')).toBe('36');
        expect(inStockUnits('1.5', '15')).toBe('22.5');
        expect(inStockUnits('3', null)).toBe('3');
        expect(inStockUnits('', '15')).toBe('');
    });

    it('only counts in packs when the item has one', () => {
        expect(factorOf('pack', '15.0000')).toBe('15.0000');
        expect(factorOf('pack', null)).toBeNull();
        expect(factorOf('base', '15.0000')).toBeNull();
    });

    it('reads as whole packs and what is left', () => {
        expect(packLabel('30', '15', 'pcs', 'strip')).toBe('2 strip');
        expect(packLabel('36.000', '15.0000', 'pcs', 'strip')).toBe(
            '2 strip + 6 pcs',
        );
        expect(packLabel('5', '15', 'pcs', 'strip')).toBe('5 pcs');
        expect(packLabel('5', '1', 'pcs', 'strip')).toBe('5 pcs');
        expect(packLabel('2.5', null, 'kg', null)).toBe('2.5 kg');
    });
});
