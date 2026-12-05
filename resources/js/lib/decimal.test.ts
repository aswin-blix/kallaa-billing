import { describe, expect, it } from 'vitest';
import { mul, price, priceText, round, toText } from './decimal';

// Prices are kept to 6 decimals, like App\Support\Money\Price (tests/Unit/PriceTest.php).
describe('price', () => {
    it('reads a price to 6 decimals', () => {
        expect(priceText(price('3.3333333'))).toBe('3.333333');
        expect(priceText(price('3.3333335'))).toBe('3.333334');
    });

    it('shows at least 2 decimals, more only when the price has them', () => {
        expect(priceText(price('50.000000'))).toBe('50.00');
        expect(priceText(price('8.25'))).toBe('8.25');
        expect(priceText(price('0'))).toBe('0.00');
        expect(priceText(price(12.5005))).toBe('12.5005');
    });

    it('adds a strip shared over its tablets back up to the strip price', () => {
        // ₹50 a strip of 15: 3.333333 a tablet; 15 tablets = 49.999995, billed as ₹50.00.
        expect(toText(round(mul(price(15), price('3.333333')), 2))).toBe(
            '50.00',
        );
    });
});
