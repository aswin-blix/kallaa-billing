/**
 * Bill maths for the billing screen. Mirrors App\Support\Sales\SaleCalculator;
 * the server recalculates on save, so these numbers are only for display.
 */
import { round } from '@/lib/purchase';

export type SaleLineInput = {
    qty: string | number;
    rate: string | number;
    discount_pct?: string | number;
    gst_rate?: string | number;
    price_includes_tax: boolean;
};

export type SaleLineResult = {
    gross: number;
    discount: number;
    billDiscountShare: number;
    taxable: number;
    tax: number;
    total: number;
};

export type SaleTotals = {
    items: number;
    qty: number;
    gross: number;
    lineDiscount: number;
    billDiscount: number;
    taxable: number;
    cgst: number;
    sgst: number;
    igst: number;
    tax: number;
    roundOff: number;
    grandTotal: number;
};

const num = (v: string | number | undefined | null): number => {
    const n = typeof v === 'number' ? v : Number(v);
    return Number.isFinite(n) ? n : 0;
};

export function calculateSale(
    lines: SaleLineInput[],
    options: {
        billDiscount: string | number;
        isTaxInvoice: boolean;
        isInterstate: boolean;
    },
): { lines: SaleLineResult[]; totals: SaleTotals } {
    const prepared = lines.map((line) => {
        const gross = round(num(line.qty) * num(line.rate));
        const discount = round((gross * num(line.discount_pct)) / 100);
        return {
            gross,
            discount,
            net: round(gross - discount),
            gst: options.isTaxInvoice ? num(line.gst_rate) : 0,
            includes: line.price_includes_tax,
        };
    });
    const sumNet = round(prepared.reduce((a, l) => a + l.net, 0));
    const billDiscount = Math.min(
        Math.max(round(num(options.billDiscount)), 0),
        sumNet,
    );

    let allocated = 0;
    const results: SaleLineResult[] = prepared.map((l, i) => {
        let share = 0;
        if (billDiscount > 0 && sumNet > 0) {
            share =
                i === prepared.length - 1
                    ? round(billDiscount - allocated)
                    : round((billDiscount * l.net) / sumNet);
            allocated = round(allocated + share);
        }
        const after = round(l.net - share);
        let taxable: number;
        let tax: number;
        if (l.includes) {
            taxable = round((after * 100) / (100 + l.gst));
            tax = round(after - taxable);
        } else {
            taxable = after;
            tax = round((taxable * l.gst) / 100);
        }
        return {
            gross: l.gross,
            discount: l.discount,
            billDiscountShare: share,
            taxable,
            tax,
            total: round(taxable + tax),
        };
    });

    const sum = (key: keyof SaleLineResult) =>
        round(results.reduce((acc, r) => acc + r[key], 0));
    const tax = sum('tax');
    const total = sum('total');
    const cgst = options.isInterstate ? 0 : round(tax / 2);
    const grandTotal = round(total, 0);

    return {
        lines: results,
        totals: {
            items: lines.length,
            qty: round(
                lines.reduce((a, l) => a + num(l.qty), 0),
                3,
            ),
            gross: sum('gross'),
            lineDiscount: sum('discount'),
            billDiscount,
            taxable: sum('taxable'),
            cgst,
            sgst: options.isInterstate ? 0 : round(tax - cgst),
            igst: options.isInterstate ? tax : 0,
            tax,
            roundOff: round(grandTotal - total),
            grandTotal,
        },
    };
}

/** Time-ordered UUID (v7) made in the browser, so a resent bill is recognised. */
export function uuidv7(): string {
    const bytes = new Uint8Array(16);
    crypto.getRandomValues(bytes);
    let ms = Date.now();
    for (let i = 5; i >= 0; i--) {
        bytes[i] = ms & 0xff;
        ms = Math.floor(ms / 256);
    }
    bytes[6] = (bytes[6] & 0x0f) | 0x70;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    const hex = Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join(
        '',
    );
    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

/** wa.me link with the bill text; phone is optional (10-digit Indian mobile gets +91). */
export function whatsappLink(phone: string | null, text: string): string {
    const digits = (phone ?? '').replace(/\D/g, '');
    const to =
        digits.length === 10 ? `91${digits}` : digits.length > 10 ? digits : '';
    return `https://wa.me/${to}?text=${encodeURIComponent(text)}`;
}
