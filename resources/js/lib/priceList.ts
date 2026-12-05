import { dec, div, mul, sub, toText } from '@/lib/decimal';

/** A price list as the billing screen gets it (App\Support\Sales\PriceLists::present). */
export type PriceList = {
    id: string;
    name: string;
    /** "X% below the selling price"; "0.00" = no rule. */
    discount_pct: string;
    /** Fixed rates by product id (an empty list may arrive as []). */
    prices: Record<string, string> | [];
};

/**
 * A customer's rate for an item, exactly as App\Support\Sales\PriceLists::price:
 * the list's fixed rate, else the selling price less the list's %, rounded to the paisa, else the selling price.
 */
export function listPrice(
    storePrice: string,
    discountPct: string,
    fixed: string | null | undefined,
): string {
    if (fixed !== null && fixed !== undefined && fixed !== '') {
        return toText(dec(fixed, 2));
    }
    const price = dec(storePrice, 2);
    const pct = dec(discountPct, 2);
    if (pct <= 0n) return toText(price);
    const hundred = dec('100', 2);
    return toText(div(mul(price, sub(hundred, pct)), hundred));
}

/** The rate for one item under a list (or the selling price when there is no list). */
export function priceFor(
    list: PriceList | null | undefined,
    productId: string,
    storePrice: string,
): string {
    if (!list) return toText(dec(storePrice, 2));
    const prices = Array.isArray(list.prices) ? {} : list.prices;
    return listPrice(storePrice, list.discount_pct, prices[productId]);
}

/**
 * The customer changed: every line still at the old customer's rate moves to the new one. A rate
 * someone typed in by hand is left alone. Rates are kept as short text ("45", "189.05") like the bill's.
 */
export function reprice<
    L extends { rate: string; item: { id: string; price: string } },
>(
    lines: L[],
    before: PriceList | null | undefined,
    after: PriceList | null | undefined,
): void {
    for (const line of lines) {
        const was = priceFor(before, line.item.id, line.item.price);
        if (Number(line.rate) === Number(was)) {
            line.rate = String(
                Number(priceFor(after, line.item.id, line.item.price)),
            );
        }
    }
}
