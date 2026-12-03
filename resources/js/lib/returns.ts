/**
 * Sale returns and purchase returns (Phase 12D): the amounts shown on the "Return items" screens.
 * Mirrors App\Support\Returns\LineShare, SaleReturnService and PurchaseReturnService exactly, so the
 * screen shows the same paise the credit or debit note will carry.
 */
import { dec, div, mul, round, sub, sum, toText } from '@/lib/decimal';
import type { Dec } from '@/lib/decimal';

/**
 * The part of a line a return takes, in proportion to the quantity; the return that brings the
 * quantity up to the whole line takes exactly what is left.
 */
export function lineShare(
    total: string,
    taken: string,
    qtyAfter: string,
    base: string,
): string {
    const left = sub(dec(total, 2), dec(taken, 2));
    const b = dec(base, 3);
    const after = dec(qtyAfter, 3);
    if (b <= 0n || after >= b) return toText(left);
    const share = sub(
        round(div(mul(dec(total, 2), after), b), 2),
        dec(taken, 2),
    );
    if (share < 0n) return '0.00';
    return toText(share > left ? left : share);
}

export type ReturnLine = {
    /** the line's quantity that carries its value (sale: qty sold; purchase: paid qty) */
    base: string;
    /** the most that can come back in all (sale: qty; purchase: qty + free qty) */
    limit: string;
    returned_qty: string;
    line_total: string;
    returned_total: string;
    /** entered now */
    qty: string;
};

export type ReturnPreview = {
    lines: string[];
    total: string;
    grand: string;
    roundOff: string;
    dueReduced: string;
    refund: string;
    /** some entered quantity is more than can come back */
    tooMany: boolean;
};

/**
 * What a return comes to and where the money goes.
 * @param wholeTakesRest  sale returns: bringing everything back takes exactly what is left of the bill
 */
export function returnPreview(
    lines: ReturnLine[],
    totals: {
        grand_total: string;
        returned_amount: string;
        balance_due: string;
    },
    wholeTakesRest: boolean,
): ReturnPreview {
    let tooMany = false;
    let everything = true;
    const amounts = lines.map((l) => {
        const qty = dec(l.qty || '0', 3);
        const before = dec(l.returned_qty, 3);
        const limit = dec(l.limit, 3);
        if (qty < 0n || before + qty > limit) tooMany = true;
        if (before + (qty > 0n ? qty : 0n) < limit) everything = false;
        if (qty <= 0n) return '0.00';
        return lineShare(
            l.line_total,
            l.returned_total,
            toText(before + qty, 3),
            l.base,
        );
    });

    const total: Dec = sum(amounts.map((a) => dec(a, 2)));
    const left = sub(
        dec(totals.grand_total, 2),
        dec(totals.returned_amount, 2),
    );
    let grand = wholeTakesRest && everything ? left : round(total, 0);
    if (grand > left) grand = left;
    if (grand < 0n) grand = 0n;

    const balance = dec(totals.balance_due, 2);
    const dueReduced = grand <= balance ? grand : balance;

    return {
        lines: amounts,
        total: toText(total),
        grand: toText(grand),
        roundOff: toText(sub(grand, total)),
        dueReduced: toText(dueReduced),
        refund: toText(sub(grand, dueReduced)),
        tooMany,
    };
}

/** Quantity still free to come back on a line. */
export function returnable(limit: string, returned: string): string {
    const left = sub(dec(limit, 3), dec(returned, 3));
    return toText(left > 0n ? left : 0n, 3);
}
