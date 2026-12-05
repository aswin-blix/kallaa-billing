import { kvGet, kvSet } from '@/lib/offline/db';
import type { PriceList } from '@/lib/priceList';
import type { Batch } from '@/lib/batches';

/** Product as the billing screen uses it (same shape as billing/lookup). */
export type CatalogueItem = {
    id: string;
    code: string;
    name: string;
    name_ta: string | null;
    barcode: string | null;
    category_id: string | null;
    unit: string | null;
    decimals: number;
    price: string;
    mrp: string | null;
    /** What price and MRP are for, in stock units (15 for a strip of 15, decision #108). Absent in a catalogue saved before: 1. */
    price_per?: string;
    /** The pack the price is for ("strip"), when prices are per pack. */
    price_unit?: string | null;
    /** The product's pack ("strip") and its size in stock units: a line may be typed in it (decision #111). */
    pack_unit?: string | null;
    pack_size?: string | null;
    gst_rate: string;
    price_includes_tax: boolean;
    track_stock: boolean;
    allow_negative_stock: boolean;
    stock: string;
    /** Batch and expiry (Phase 12E): sellable batches, nearest expiry first. Absent in a catalogue saved before. */
    track_batches?: boolean;
    batches?: Batch[];
    image_url: string | null;
    scale_code?: string | null;
    is_highlighted?: boolean;
    scale_qty?: string;
    /** Sizes (Phase 12F): the group this item is one size of. Absent in a catalogue saved before. */
    group_id?: string | null;
    group_name?: string | null;
    group_name_ta?: string | null;
    size?: string | null;
    /** Medicines (Phase 12G). Absent in a catalogue saved before. */
    drug_schedule?: string | null;
    composition?: string | null;
    is_narcotic?: boolean;
};

export type CatalogueCustomer = {
    id: string;
    code: string;
    name: string;
    phone: string | null;
    gstin: string | null;
    state_code: string | null;
    credit_limit: string;
    due_amount: string;
    price_list_id?: string | null;
};

export type Numbering = {
    prefix: string;
    series: string;
    fiscal_year: string;
    next: number;
};

export type CatalogueStore = {
    id: string;
    name: string;
    name_ta: string | null;
    address: string;
    phone: string | null;
    gstin: string | null;
    receipt_width: number;
    receipt_footer: string | null;
    is_tax_invoice: boolean;
    /** Composition scheme: bills of supply carry the wording the GST rules ask for. */
    is_composition?: boolean;
    state_code: string | null;
    scale_prefix: string;
    scale_item_digits: number;
    scale_value: 'weight' | 'price';
    licence_expires_on: string | null;
};

export type Catalogue = {
    version: string;
    /** When this browser last got it (a 304 keeps the server's older "version"). */
    downloadedAt?: string;
    store: CatalogueStore;
    numbering: Numbering | null;
    products: CatalogueItem[];
    customers: CatalogueCustomer[];
    /** Wholesale / dealer rates (absent in a catalogue saved before Phase 12B). */
    priceLists?: PriceList[];
    paymentMethods: { id: string; name: string; kind: string }[];
    categories: { id: string; name: string; name_ta: string | null }[];
};

const key = (storeId: string) => `catalogue:${storeId}`;

export async function cachedCatalogue(
    storeId: string,
): Promise<Catalogue | undefined> {
    return kvGet<Catalogue>(key(storeId));
}

/** Download a fresh copy (throws when offline). */
export async function downloadCatalogue(
    url: string,
    storeId: string,
): Promise<Catalogue> {
    const response = await fetch(url, {
        headers: { Accept: 'application/json' },
        credentials: 'same-origin',
    });
    if (!response.ok) throw new Error(`Catalogue: HTTP ${response.status}`);
    // An unchanged catalogue comes back from the browser's HTTP cache (ETag / 304).
    const catalogue = {
        ...((await response.json()) as Catalogue),
        downloadedAt: new Date().toISOString(),
    };
    await kvSet(key(storeId), catalogue);
    return catalogue;
}

/** Keep the local stock figures roughly right after an offline bill. */
export async function deductStock(
    storeId: string,
    lines: { id: string; qty: number }[],
): Promise<void> {
    const catalogue = await cachedCatalogue(storeId);
    if (!catalogue) return;
    for (const line of lines) {
        const item = catalogue.products.find((p) => p.id === line.id);
        if (item?.track_stock) {
            item.stock = String(
                Math.round((Number(item.stock) - line.qty) * 1000) / 1000,
            );
        }
    }
    await kvSet(key(storeId), catalogue);
}

/** EAN-13 check digit, as App\Support\Sales\ScaleBarcode::checkDigitOk. */
function checkDigitOk(code: string): boolean {
    let sum = 0;
    for (let i = 0; i < 12; i++) sum += Number(code[i]) * (i % 2 === 0 ? 1 : 3);
    return (10 - (sum % 10)) % 10 === Number(code[12]);
}

/** Weighing-scale label → item code and quantity (mirrors ScaleBarcode::parse). */
export function parseScale(
    code: string,
    store: CatalogueStore,
): { scaleCode: string; value: number; kind: 'weight' | 'price' } | null {
    if (
        !/^\d{13}$/.test(code) ||
        !code.startsWith(store.scale_prefix) ||
        !checkDigitOk(code)
    ) {
        return null;
    }
    const prefixLength = store.scale_prefix.length;
    const valueDigits = 12 - prefixLength - store.scale_item_digits;
    if (valueDigits < 3) return null;
    const item = code.slice(
        prefixLength,
        prefixLength + store.scale_item_digits,
    );
    const raw = Number(code.slice(prefixLength + store.scale_item_digits, 12));
    if (raw === 0) return null;
    const kind = store.scale_value === 'price' ? 'price' : 'weight';
    return {
        scaleCode: item.replace(/^0+/, '') || '0',
        value: kind === 'weight' ? raw / 1000 : raw / 100,
        kind,
    };
}

/** Search like billing/lookup does on the server: scale label, exact code / barcode, then names. */
export function searchCatalogue(
    catalogue: Catalogue,
    term: string,
    category?: string,
): { data: CatalogueItem[]; exact: boolean } {
    const q = term.trim();
    const scale = parseScale(q, catalogue.store);
    if (scale) {
        const item = catalogue.products.find(
            (p) => p.scale_code === scale.scaleCode,
        );
        if (item) {
            const price = Number(item.price);
            const qty =
                scale.kind === 'weight'
                    ? scale.value
                    : price > 0
                      ? Math.round((scale.value / price) * 1000) / 1000
                      : 1;
            return {
                data: [{ ...item, scale_qty: qty.toFixed(3) }],
                exact: true,
            };
        }
    }

    let items = catalogue.products;
    if (category) items = items.filter((p) => p.category_id === category);
    if (!q) {
        return {
            data: [...items]
                .sort(
                    (a, b) =>
                        Number(!!b.is_highlighted) - Number(!!a.is_highlighted),
                )
                .slice(0, 60),
            exact: false,
        };
    }

    const lower = q.toLowerCase();
    const exact = items.find(
        (p) => p.barcode === q || p.code.toLowerCase() === lower,
    );
    if (exact) return { data: [exact], exact: true };

    const words = lower.split(/\s+/).filter(Boolean);
    const matches = items.filter((p) => {
        const haystack =
            `${p.name} ${p.name_ta ?? ''} ${p.code} ${p.barcode ?? ''} ${p.composition ?? ''}`.toLowerCase();
        return words.every((w) => haystack.includes(w));
    });
    matches.sort(
        (a, b) =>
            Number(!!b.is_highlighted) - Number(!!a.is_highlighted) ||
            Number(b.name.toLowerCase().startsWith(lower)) -
                Number(a.name.toLowerCase().startsWith(lower)) ||
            a.name.localeCompare(b.name),
    );
    return { data: matches.slice(0, 20), exact: false };
}

export function searchCustomers(
    catalogue: Catalogue,
    term: string,
): CatalogueCustomer[] {
    const q = term.trim().toLowerCase();
    const digits = q.replace(/\D/g, '');
    return catalogue.customers
        .filter(
            (c) =>
                !q ||
                c.name.toLowerCase().includes(q) ||
                c.code.toLowerCase().includes(q) ||
                (digits.length >= 3 && (c.phone ?? '').includes(digits)),
        )
        .slice(0, 15);
}
