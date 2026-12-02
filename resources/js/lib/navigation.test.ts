import { describe, expect, it } from 'vitest';
import { visibleNavigation } from './navigation';

const all = [
    'billing.use',
    'masters.manage',
    'stock.manage',
    'reports.view',
    'settings.store',
];
const titles = (features: Parameters<typeof visibleNavigation>[2]) =>
    visibleNavigation(all, false, features).flatMap((g) =>
        g.items.map((i) => i.title),
    );

describe('menus follow the kind of business', () => {
    it('shows everything when the kind of business is not known', () => {
        expect(titles(null)).toContain('Wastage');
        expect(titles(null)).toContain('Processing / yield');
    });

    it('hides stock pages from a services business but keeps products and purchases', () => {
        const services = titles([]);
        for (const hidden of [
            'Stock balance',
            'Stock movements',
            'Stock counts',
            'Reorder',
            'Wastage',
            'Transfers',
            'Processing / yield',
        ]) {
            expect(services).not.toContain(hidden);
        }
        expect(services).toContain('Products');
        expect(services).toContain('Purchases');
        expect(services).toContain('Business type');
    });

    it('keeps processing only for trades that repack or cut', () => {
        expect(titles(['stock'])).toContain('Wastage');
        expect(titles(['stock'])).not.toContain('Processing / yield');
        expect(titles(['stock', 'processing'])).toContain('Processing / yield');
    });
});
