import { add, dec, toText } from '@/lib/decimal';

/**
 * Batch and expiry on the counter (Phase 12E). The server sends, for a batch-tracked product, the
 * batches that can be sold today in the order they are used: the "no batch" row first, then the
 * nearest expiry (App\Support\Stock\Batches::fefoRows). The batch is picked by itself; the cashier
 * never chooses one.
 */
export type Batch = {
    batch_no: string | null;
    expiry_date: string | null;
    mrp: string | null;
    qty: string;
};

export type BatchItem = {
    id: string;
    track_batches?: boolean;
    batches?: Batch[];
};

/**
 * The lowest MRP among the batches that would cover `qty` after `skip` already taken (an earlier
 * line of the same item), first expiry first. Null when none of them has an MRP. Same as
 * App\Support\Stock\Batches::coverMrp.
 */
export function coverMrp(
    batches: Batch[],
    skip: string | number,
    qty: string | number,
): string | null {
    const from = dec(skip, 3);
    const to = add(from, dec(qty, 3));
    let at = 0n;
    let lowest: bigint | null = null;
    for (const b of batches) {
        const end = add(at, dec(b.qty, 3));
        if (end > from && at < to && b.mrp !== null && b.mrp !== '') {
            const mrp = dec(b.mrp, 2);
            if (lowest === null || mrp < lowest) lowest = mrp;
        }
        at = end;
        if (at >= to) break;
    }
    return lowest === null ? null : toText(lowest);
}

/** The batch the next unit of this item comes from, to show on the line. */
export function nextBatch(
    batches: Batch[] | undefined,
    skip: string | number = 0,
): Batch | null {
    if (!batches) return null;
    const from = dec(skip, 3);
    let at = 0n;
    for (const b of batches) {
        at = add(at, dec(b.qty, 3));
        if (at > from) return b;
    }
    return null;
}

type RatedLine = {
    item: BatchItem;
    qty: string;
    rate: string;
    /** The rate this line was last given by itself (not typed), to tell it from a typed one. */
    auto?: string;
    /**
     * The batches this line's goods already left from (a bill made from a delivery challan). When
     * set they decide the MRP instead of the item's batches on the shelf.
     */
    batches?: Batch[] | null;
};

/**
 * Keep each batch-tracked line at or below the MRP of the batches it will be sold from, as the
 * server checks (App\Support\Stock\BatchMrpCap). Lines of one item are taken one after another.
 * A rate the line got by itself follows the batch (it can go back up when fewer are sold); a rate
 * typed by hand is only brought down to the MRP. `base` is the line's rate before batches: the
 * selling price or the customer's price list rate. `qtyOf` is the line's quantity in stock units
 * (a line typed in strips counts its tablets, decision #111).
 */
export function capBatchRates<L extends RatedLine>(
    lines: L[],
    base: (line: L) => string,
    qtyOf: (line: L) => string = (line) => line.qty,
): void {
    const taken = new Map<string, string>();
    for (const line of lines) {
        const qty = qtyOf(line);
        let cap: string | null;
        if (line.batches) {
            cap = coverMrp(line.batches, 0, qty);
        } else {
            if (!line.item.track_batches || !line.item.batches) continue;
            const skip = taken.get(line.item.id) ?? '0';
            taken.set(line.item.id, toText(add(dec(skip, 3), dec(qty, 3)), 3));
            cap = coverMrp(line.item.batches, skip, qty);
        }

        const start = dec(base(line), 2);
        const auto = cap !== null && dec(cap, 2) < start ? cap : toText(start);
        const rate = dec(line.rate, 2);
        const byItself =
            line.rate === '' ||
            rate === start ||
            (line.auto !== undefined && rate === dec(line.auto, 2));

        if (byItself) {
            if (rate !== dec(auto, 2)) line.rate = String(Number(auto));
        } else if (cap !== null && rate > dec(cap, 2)) {
            line.rate = String(Number(cap));
        }
        line.auto = auto;
    }
}

/** An expiry date as printed on strips: MM/YY (a batch is good through its expiry date). */
export function expiryText(date: string | null | undefined): string {
    if (!date) return '';
    const [y, m] = date.split('-');
    return y && m ? `${m}/${y.slice(2)}` : date;
}

/** A batch a bill or challan line was sold from, as the bill page receives it. */
export type SoldBatch = {
    batch_no: string;
    expiry_date: string | null;
    mrp?: string | null;
    qty: string;
};

/**
 * "Batch B2 · Exp 01/27", or across batches "Batch B2 · Exp 01/27 ×4, B3 · Exp 12/27 ×2".
 * `t` gives the words "Batch" and "Exp" in the shop's language.
 */
export function soldBatchText(
    batches: SoldBatch[] | undefined,
    t: (key: string) => string,
): string {
    if (!batches?.length) return '';
    const many = batches.length > 1;
    const parts = batches.map((b) => {
        let text = b.batch_no;
        if (b.expiry_date)
            text += ` · ${t('Exp')} ${expiryText(b.expiry_date)}`;
        if (many) text += ` ×${Number(b.qty)}`;
        return text;
    });
    return `${t('Batch')} ${parts.join(', ')}`;
}

/** A batch row the store holds, as stock counts, write-offs and transfers receive it. */
export type HeldBatch = {
    id: string;
    batch_no: string | null;
    expiry_date: string | null;
    mrp: string | null;
    qty: string;
};

/** A batch is good through its expiry date; `today` is YYYY-MM-DD in the shop's day. */
export function isExpired(
    batch: { expiry_date: string | null } | null | undefined,
    today: string,
): boolean {
    return !!batch?.expiry_date && batch.expiry_date < today;
}
