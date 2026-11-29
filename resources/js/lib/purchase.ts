/**
 * Purchase maths for the form preview. Mirrors App\Support\Purchases\PurchaseCalculator;
 * the server recalculates on save, so these numbers are only for display.
 */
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

const num = (v: string | number | undefined | null): number => {
    const n = typeof v === 'number' ? v : Number(v);
    return Number.isFinite(n) ? n : 0;
};

/** Round half away from zero, like PHP's bcround. */
export const round = (v: number, places = 2): number => {
    const f = 10 ** places;
    return (Math.sign(v) * Math.round(Math.abs(v) * f + Number.EPSILON)) / f;
};

export function calculatePurchase(
    lines: PurchaseLineInput[],
    options: {
        pricesIncludeTax: boolean;
        isInterstate: boolean;
        otherCharges: string | number;
        claimsInputTax: boolean;
    },
): { lines: PurchaseLineResult[]; totals: PurchaseTotals } {
    const results: PurchaseLineResult[] = lines.map((line) => {
        const gross = round(num(line.qty) * num(line.rate));
        const discount = round((gross * num(line.discount_pct)) / 100);
        const net = round(gross - discount);
        const gst = num(line.gst_rate);
        let taxable: number;
        let tax: number;

        if (options.pricesIncludeTax) {
            taxable = round((net * 100) / (100 + gst));
            tax = round(net - taxable);
        } else {
            taxable = net;
            tax = round((taxable * gst) / 100);
        }

        return {
            gross,
            discount,
            taxable,
            tax,
            total: round(taxable + tax),
            unitCost: 0,
        };
    });

    const sum = (key: keyof PurchaseLineResult) =>
        round(results.reduce((acc, r) => acc + r[key], 0));
    const taxableSum = sum('taxable');
    const taxSum = sum('tax');
    const other = round(num(options.otherCharges));

    let allocated = 0;
    results.forEach((r, i) => {
        let share = 0;
        if (other !== 0 && taxableSum > 0) {
            share =
                i === results.length - 1
                    ? round(other - allocated)
                    : round((other * r.taxable) / taxableSum);
            allocated = round(allocated + share);
        }
        let landed = r.taxable + share;
        if (!options.claimsInputTax) landed += r.tax;
        const units = num(lines[i].qty) + num(lines[i].free_qty);
        r.unitCost = units > 0 ? round(landed / units, 4) : 0;
    });

    const cgst = options.isInterstate ? 0 : round(taxSum / 2);
    const sgst = options.isInterstate ? 0 : round(taxSum - cgst);
    const igst = options.isInterstate ? taxSum : 0;
    const total = round(taxableSum + taxSum + other);
    const grandTotal = round(total, 0);

    return {
        lines: results,
        totals: {
            gross: sum('gross'),
            discount: sum('discount'),
            taxable: taxableSum,
            cgst,
            sgst,
            igst,
            tax: taxSum,
            other,
            roundOff: round(grandTotal - total),
            grandTotal,
        },
    };
}
