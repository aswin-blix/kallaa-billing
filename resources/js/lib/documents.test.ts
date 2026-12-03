import { describe, expect, it } from 'vitest';
import { addDays, makeLabel, nextKinds, statusLabel } from '@/lib/documents';
import { visibleNavigation } from '@/lib/navigation';

describe('documents', () => {
    it('offers the follow-on documents only while open (SaleDocument::NEXT)', () => {
        expect(nextKinds('quotation', 'open')).toEqual([
            'order',
            'challan',
            'invoice',
        ]);
        expect(nextKinds('order', 'open')).toEqual(['challan', 'invoice']);
        expect(nextKinds('challan', 'open')).toEqual(['invoice']);
        expect(nextKinds('quotation', 'done')).toEqual([]);
        expect(nextKinds('challan', 'cancelled')).toEqual([]);
        expect(makeLabel('invoice')).toBe('Make bill');
    });

    it('shows an open quotation past its date as expired', () => {
        expect(statusLabel('open', '2026-11-09', '2026-11-10')).toBe('Expired');
        expect(statusLabel('open', '2026-11-10', '2026-11-10')).toBe('Open');
        expect(statusLabel('open', null, '2026-11-10')).toBe('Open');
        expect(statusLabel('done', '2026-11-01', '2026-11-10')).toBe('Done');
        expect(statusLabel('cancelled', null, '2026-11-10')).toBe('Cancelled');
    });

    it('adds days across months and years', () => {
        expect(addDays('2026-11-25', 7)).toBe('2026-12-02');
        expect(addDays('2026-12-20', 15)).toBe('2027-01-04');
        expect(addDays('2028-02-28', 1)).toBe('2028-02-29');
    });

    it('shows the desk documents to wholesale and services, not to a grocery shop', () => {
        const titles = (features: Parameters<typeof visibleNavigation>[2]) =>
            visibleNavigation(
                ['billing.use', 'documents.manage'],
                false,
                features,
            )
                .flatMap((g) => g.items)
                .map((i) => i.title);
        expect(titles(['stock', 'processing', 'documents'])).toContain(
            'Quotes, orders & challans',
        );
        expect(titles(['documents'])).toContain('New invoice');
        expect(titles(['stock', 'scale', 'processing'])).not.toContain(
            'New invoice',
        );
        // A cashier never sees them.
        expect(
            visibleNavigation(['billing.use'], false, ['documents'])
                .flatMap((g) => g.items)
                .map((i) => i.title),
        ).not.toContain('New invoice');
    });
});
