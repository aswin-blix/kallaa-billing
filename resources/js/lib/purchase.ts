/**
 * Purchase maths for the form preview. Mirrors App\Support\Purchases\PurchaseCalculator step by
 * step; the server recalculates on save. Checked by tests/fixtures/calculator-parity.json.
 */
import {
    add,
    dec,
    div,
    mul,
    round as decRound,
    roundNumber,
    sub,
    sum,
    toNumber,
} from '@/lib/decimal';
import type { Dec } from '@/lib/decimal';

const round2 = (v: Dec): Dec => decRound(v, 2);
export type PurchaseLineInput = {
    qty: string | number;
    free_qty?: string | number;
    rate: string | number;
    discount_pct?: string | number;
    gst_rate?: string | number;
};

export type PurchaseLineResult = {
    gross: number;
    discount: number;
    taxable: number;
    tax: number;
    total: number;
    unitCost: number;
};

export type PurchaseTotals = {
    gross: number;
    discount: number;
    taxable: number;
    cgst: number;
    sgst: number;
    igst: number;
    tax: number;
    other: number;
    roundOff: number;
    grandTotal: number;
};

/** Round a number half away from zero, like PHP's bcround (no float surprises: 1.005 → 1.01). */
export const round = roundNumber;

/** Same steps and rounding as the server (exact decimals, see decimal.ts). */
export function calculatePurchase(
    lines: PurchaseLineInput[],
    options: {
        pricesIncludeTax: boolean;
        isInterstate: boolean;
        otherCharges: string | number;
        claimsInputTax: boolean;
    },
): { lines: PurchaseLineResult[]; totals: PurchaseTotals } {
    const hundred = dec(100, 0);
    const exact = lines.map((line) => {
        const qty = dec(line.qty, 3);
        const free = dec(line.free_qty ?? 0, 3);
        const gross = round2(mul(qty, dec(line.rate, 4)));
        const discount = round2(
            div(mul(gross, dec(line.discount_pct ?? 0, 2)), hundred),
        );
        const net = sub(gross, discount);
        const gst = dec(line.gst_rate ?? 0, 2);
        let taxable: Dec;
        let tax: Dec;
        if (options.pricesIncludeTax) {
            taxable = round2(div(mul(net, hundred), add(hundred, gst)));
            tax = sub(net, taxable);
        } else {
            taxable = net;
            tax = round2(div(mul(taxable, gst), hundred));
        }
        return { qty, free, gross, discount, taxable, tax, unitCost: 0n };
    });

    const taxableSum = sum(exact.map((r) => r.taxable));
    const taxSum = sum(exact.map((r) => r.tax));
    const other = dec(options.otherCharges, 2);

    // Other charges are spread by taxable value; the last line takes the rounding remainder.
    let allocated = 0n;
    exact.forEach((r, i) => {
        let share = 0n;
        if (other !== 0n && taxableSum > 0n) {
            share =
                i === exact.length - 1
                    ? sub(other, allocated)
                    : round2(div(mul(other, r.taxable), taxableSum));
            allocated = add(allocated, share);
        }
        let landed = add(r.taxable, share);
        if (!options.claimsInputTax) landed = add(landed, r.tax);
        r.unitCost = decRound(div(landed, add(r.qty, r.free)), 4);
    });

    const cgst = options.isInterstate ? 0n : round2(div(taxSum, dec(2, 0)));
    const total = add(add(taxableSum, taxSum), other);
    const grandTotal = decRound(total, 0);

    return {
        lines: exact.map((r) => ({
            gross: toNumber(r.gross),
            discount: toNumber(r.discount),
            taxable: toNumber(r.taxable),
            tax: toNumber(r.tax),
            total: toNumber(add(r.taxable, r.tax)),
            unitCost: toNumber(r.unitCost),
        })),
        totals: {
            gross: toNumber(sum(exact.map((r) => r.gross))),
            discount: toNumber(sum(exact.map((r) => r.discount))),
            taxable: toNumber(taxableSum),
            cgst: toNumber(cgst),
            sgst: toNumber(options.isInterstate ? 0n : sub(taxSum, cgst)),
            igst: toNumber(options.isInterstate ? taxSum : 0n),
            tax: toNumber(taxSum),
            other: toNumber(other),
            roundOff: toNumber(sub(grandTotal, total)),
            grandTotal: toNumber(grandTotal),
        },
    };
}
