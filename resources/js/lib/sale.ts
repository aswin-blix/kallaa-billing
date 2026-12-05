/**
 * Bill maths for the billing screen. Mirrors App\Support\Sales\SaleCalculator step by step;
 * the server recalculates on save. Checked against the server by tests/fixtures/calculator-parity.json.
 */
import {
    add,
    dec,
    div,
    lineAmount,
    max,
    min,
    mul,
    round,
    spread,
    sub,
    sum,
    toNumber,
} from '@/lib/decimal';
import type { Dec } from '@/lib/decimal';

export type SaleLineInput = {
    qty: string | number;
    rate: string | number;
    /** What the rate is for, in stock units (15 for a rate per strip of 15); 1 when missing. */
    rate_per?: string | number;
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

/**
 * Same steps and rounding as the server (exact decimals, see decimal.ts), so the preview and an
 * offline receipt match the saved bill to the paisa.
 */
export function calculateSale(
    lines: SaleLineInput[],
    options: {
        billDiscount: string | number;
        isTaxInvoice: boolean;
        isInterstate: boolean;
    },
): { lines: SaleLineResult[]; totals: SaleTotals } {
    const hundred = dec(100, 0);
    const prepared = lines.map((line) => {
        const qty = dec(line.qty, 3);
        const gross = lineAmount(
            qty,
            dec(line.rate, 2),
            dec(line.rate_per ?? 1, 4),
        );
        const discount = round(
            div(mul(gross, dec(line.discount_pct ?? 0, 2)), hundred),
            2,
        );
        return {
            qty,
            gross,
            discount,
            net: sub(gross, discount),
            gst: options.isTaxInvoice ? dec(line.gst_rate ?? 0, 2) : 0n,
            includes: line.price_includes_tax,
        };
    });
    const sumNet = sum(prepared.map((l) => l.net));
    // The server refuses a bill discount outside 0 … bill value; the screen just limits it.
    const billDiscount = min(max(dec(options.billDiscount, 2), 0n), sumNet);

    // Spread over lines by net value; never more than a line is worth (see decimal.ts spread).
    const shares = spread(
        billDiscount,
        prepared.map((l) => (l.net > 0n ? l.net : 0n)),
        true,
    );
    const exact = prepared.map((l, i) => {
        const share = shares[i];
        const after = sub(l.net, share);
        let taxable: Dec;
        let tax: Dec;
        if (l.includes) {
            taxable = round(div(mul(after, hundred), add(hundred, l.gst)), 2);
            tax = sub(after, taxable);
        } else {
            taxable = after;
            tax = round(div(mul(taxable, l.gst), hundred), 2);
        }
        return {
            gross: l.gross,
            discount: l.discount,
            share,
            taxable,
            tax,
            total: add(taxable, tax),
        };
    });

    const total = sum(exact.map((r) => r.total));
    const tax = sum(exact.map((r) => r.tax));
    const cgst = options.isInterstate ? 0n : round(div(tax, dec(2, 0)), 2);
    const grandTotal = round(total, 0);

    return {
        lines: exact.map((r) => ({
            gross: toNumber(r.gross),
            discount: toNumber(r.discount),
            billDiscountShare: toNumber(r.share),
            taxable: toNumber(r.taxable),
            tax: toNumber(r.tax),
            total: toNumber(r.total),
        })),
        totals: {
            items: lines.length,
            qty: toNumber(sum(prepared.map((l) => l.qty))),
            gross: toNumber(sum(exact.map((r) => r.gross))),
            lineDiscount: toNumber(sum(exact.map((r) => r.discount))),
            billDiscount: toNumber(billDiscount),
            taxable: toNumber(sum(exact.map((r) => r.taxable))),
            cgst: toNumber(cgst),
            sgst: toNumber(options.isInterstate ? 0n : sub(tax, cgst)),
            igst: toNumber(options.isInterstate ? tax : 0n),
            tax: toNumber(tax),
            roundOff: toNumber(sub(grandTotal, total)),
            grandTotal: toNumber(grandTotal),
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
