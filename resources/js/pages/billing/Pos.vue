<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import {
    Banknote,
    CheckCircle2,
    CloudOff,
    MessageCircle,
    RefreshCw,
    Minus,
    MonitorSmartphone,
    PauseCircle,
    Plus,
    Printer,
    Search,
    ShoppingCart,
    Tags,
    Trash2,
    UserPlus,
    UserRound,
    X,
} from '@lucide/vue';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    watch,
} from 'vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useOfflineBilling } from '@/composables/useOfflineBilling';
import { useTrans } from '@/composables/useTrans';
import { formatDateTime, formatMoney, formatQuantity } from '@/lib/format';
import { searchCatalogue, searchCustomers } from '@/lib/offline/catalogue';
import { printReceipt } from '@/lib/offline/receipt';
import { keepBillingOffline } from '@/lib/offline/serviceWorker';
import type { OfflineReceipt } from '@/lib/offline/receipt';
import { round } from '@/lib/purchase';
import { capBatchRates, expiryText, nextBatch } from '@/lib/batches';
import type { Batch } from '@/lib/batches';
import { priceFor, reprice } from '@/lib/priceList';
import type { PriceList } from '@/lib/priceList';
import { factorOf, inStockUnits, packLabel } from '@/lib/packs';
import type { QtyUnit } from '@/lib/packs';
import { calculateSale, uuidv7, whatsappLink } from '@/lib/sale';
import { flattenSizes, groupBySize } from '@/lib/sizes';
import {
    catalogue as catalogueRoute,
    customers as customersRoute,
    lookup,
    priceList as priceListRoute,
    review as reviewRoute,
    store as storeSale,
    sync as syncRoute,
    upiQr,
} from '@/routes/billing';
import { index as countersIndex } from '@/routes/counters';
import { index as salesIndex } from '@/routes/sales';

type Item = {
    /** Medicines (Phase 12G). */
    drug_schedule?: string | null;
    composition?: string | null;
    is_narcotic?: boolean;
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
    /** Price and MRP are for this many stock units (15 for a strip of 15, decision #108); 1 when missing. */
    price_per?: string;
    /** The pack the price is for ("strip"), when prices are per pack. */
    price_unit?: string | null;
    /** The product's pack ("strip") and how many stock units it holds: a line may be typed in it (decision #111). */
    pack_unit?: string | null;
    pack_size?: string | null;
    gst_rate: string;
    price_includes_tax: boolean;
    track_stock: boolean;
    allow_negative_stock: boolean;
    stock: string;
    image_url: string | null;
    scale_qty?: string;
    /** Sizes (Phase 12F): this item is one size of a group. */
    group_id?: string | null;
    group_name?: string | null;
    group_name_ta?: string | null;
    size?: string | null;
    /** Batch and expiry (Phase 12E): sellable batches, nearest expiry first. */
    track_batches?: boolean;
    batches?: Batch[];
};
type Line = {
    key: string;
    item: Item;
    qty: string;
    /** Typed in the item's pack (strips) or in stock units; strips first for an item with a pack (decision #111). */
    unit?: QtyUnit;
    rate: string;
    discount_pct: string;
    /** The rate the line got by itself (batch MRP), to tell it from a typed one. */
    auto?: string;
};
type Customer = {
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
type Payment = { payment_method_id: string; amount: string; reference: string };
type Method = { id: string; name: string; kind: string };
type Mode = 'simple' | 'quick' | 'expert';
type Bill = {
    id: string;
    lines: Line[];
    customer: Customer | null;
    customerName: string;
    customerPhone: string;
    billDiscount: string;
    notes: string;
    /** The customer's price list (wholesale / dealer rates), if they have one. */
    priceList: PriceList | null;
};
type Held = Bill & { heldAt: string };
type SavedSale = {
    id: string;
    number: string;
    grand_total: string;
    paid_amount: string;
    change_returned: string;
    balance_due: string;
    customer_phone: string | null;
    print_url: string;
    share_url: string;
    /** Made offline: printed here, sent to the server later. */
    offline?: boolean;
};

const props = defineProps<{
    store: {
        name: string;
        is_tax_invoice: boolean;
        state_code: string | null;
        has_upi: boolean;
    };
    counter: { id: string; code: string; name: string } | null;
    paymentMethods: Method[];
    canChangePrice: boolean;
    canManageCounters: boolean;
    canReview: boolean;
    tiles: Item[];
    categories: { id: string; name: string; name_ta: string | null }[];
    maxLines: number;
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'New bill', href: salesIndex() }] },
});

const { t, locale } = useTrans();
const page = usePage();
const money = (v: string | number) => formatMoney(v, locale.value);
const label = (i: { name: string; name_ta: string | null }) =>
    locale.value === 'ta' && i.name_ta ? i.name_ta : i.name;
const storeKey = computed(() => page.props.tenant?.currentStore?.id ?? 'store');

/* ---------- Offline: local catalogue, number series and the queue of waiting bills ---------- */
const offline = useOfflineBilling(storeKey, {
    catalogue: catalogueRoute.url(),
    sync: syncRoute.url(),
});

/* ---------- Mode ---------- */
const mode = ref<Mode>(
    (localStorage.getItem('kallaa.billing.mode') as Mode | null) ?? 'quick',
);
watch(mode, (m) => {
    localStorage.setItem('kallaa.billing.mode', m);
    focusSearch();
});

/* ---------- Current bill (kept in localStorage so a reload loses nothing) ---------- */
const blankBill = (): Bill => ({
    id: uuidv7(),
    lines: [],
    customer: null,
    customerName: '',
    customerPhone: '',
    billDiscount: '',
    notes: '',
    priceList: null,
});
const cartKey = () => `kallaa.billing.cart.${storeKey.value}`;
const heldKey = () => `kallaa.billing.held.${storeKey.value}`;

/**
 * Read what this browser saved, checking its shape: an old version, another tab or a damaged value
 * must never break the billing screen. Anything unusable is dropped and removed.
 */
function loadJson<T>(
    key: string,
    parse: (value: unknown) => T | null,
    fallback: T,
): T {
    try {
        const raw = localStorage.getItem(key);
        if (!raw) return fallback;
        const value = parse(JSON.parse(raw));
        if (value !== null) return value;
    } catch {
        // Not JSON: fall through.
    }
    try {
        localStorage.removeItem(key);
    } catch {
        // Storage blocked.
    }
    return fallback;
}

const isObject = (v: unknown): v is Record<string, unknown> =>
    typeof v === 'object' && v !== null && !Array.isArray(v);
const text = (v: unknown): string =>
    typeof v === 'string' ? v : typeof v === 'number' ? String(v) : '';

/** A line's quantity in stock units: strips are counted in tablets, as the server keeps them. */
const stockQty = (line: Line): string =>
    inStockUnits(line.qty, factorOf(line.unit, line.item.pack_size));

function parseLine(v: unknown): Line | null {
    if (!isObject(v) || !isObject(v.item)) return null;
    const item = v.item;
    if (typeof item.id !== 'string' || typeof item.name !== 'string')
        return null;
    return {
        key: typeof v.key === 'string' ? v.key : uuidv7(),
        item: item as unknown as Item,
        qty: text(v.qty) || '1',
        unit: v.unit === 'pack' ? 'pack' : 'base',
        rate: text(v.rate),
        discount_pct: text(v.discount_pct),
        auto: typeof v.auto === 'string' ? v.auto : undefined,
    };
}

function parsePriceList(v: unknown): PriceList | null {
    if (
        !isObject(v) ||
        typeof v.id !== 'string' ||
        typeof v.name !== 'string' ||
        typeof v.discount_pct !== 'string'
    )
        return null;
    const prices = isObject(v.prices)
        ? (v.prices as Record<string, string>)
        : {};
    return { id: v.id, name: v.name, discount_pct: v.discount_pct, prices };
}

function parseBill(v: unknown): Bill | null {
    if (!isObject(v) || !Array.isArray(v.lines)) return null;
    const customer =
        isObject(v.customer) &&
        typeof v.customer.id === 'string' &&
        typeof v.customer.name === 'string'
            ? (v.customer as unknown as Customer)
            : null;
    return {
        id: typeof v.id === 'string' && v.id !== '' ? v.id : uuidv7(),
        lines: v.lines.map(parseLine).filter((l): l is Line => l !== null),
        customer,
        customerName: text(v.customerName),
        customerPhone: text(v.customerPhone),
        billDiscount: text(v.billDiscount),
        notes: text(v.notes),
        priceList: customer ? parsePriceList(v.priceList) : null,
    };
}

function parseHeld(v: unknown): Held[] | null {
    if (!Array.isArray(v)) return null;
    return v.flatMap((h) => {
        const b = parseBill(h);
        return b && isObject(h) && typeof h.heldAt === 'string'
            ? [{ ...b, heldAt: h.heldAt }]
            : [];
    });
}

const bill = ref<Bill>(loadJson(cartKey(), parseBill, blankBill()));
const held = ref<Held[]>(loadJson(heldKey(), parseHeld, []));
// Never above the MRP of the batch a line will be sold from (Phase 12E); the server checks the same.
watch(
    () =>
        bill.value.lines
            .map((l) => [l.item.id, l.qty, l.unit, l.rate].join('|'))
            .join(),
    () =>
        capBatchRates(
            bill.value.lines,
            (l) => priceFor(bill.value.priceList, l.item.id, l.item.price),
            stockQty,
        ),
    { immediate: true },
);

watch(bill, (b) => localStorage.setItem(cartKey(), JSON.stringify(b)), {
    deep: true,
});
watch(held, (h) => localStorage.setItem(heldKey(), JSON.stringify(h)), {
    deep: true,
});

/** IGST only for a registered (GSTIN) customer of another state, as SaleService::isInterstate(). */
const isInterstate = computed(
    () =>
        !!props.store.state_code &&
        !!bill.value.customer?.gstin &&
        !!bill.value.customer.state_code &&
        bill.value.customer.state_code !== props.store.state_code,
);

const calc = computed(() =>
    calculateSale(
        bill.value.lines.map((l) => ({
            qty: stockQty(l),
            rate: l.rate,
            rate_per: l.item.price_per ?? 1,
            discount_pct: l.discount_pct,
            gst_rate: l.item.gst_rate,
            price_includes_tax: l.item.price_includes_tax,
        })),
        {
            billDiscount: bill.value.billDiscount,
            isTaxInvoice: props.store.is_tax_invoice,
            isInterstate: isInterstate.value,
        },
    ),
);
const total = computed(() => calc.value.totals.grandTotal);

const trim = (v: string | number) => String(Number(v));

function addItem(item: Item, qty?: string): void {
    const addQty = Number(qty ?? item.scale_qty ?? 1);
    const existing = bill.value.lines.find((l) => l.item.id === item.id);
    if (existing && !item.scale_qty) {
        existing.qty = trim(round(Number(existing.qty) + addQty, 3));
        flash(existing.key);
        return;
    }
    if (bill.value.lines.length >= props.maxLines) return;
    const key = uuidv7();
    bill.value.lines.push({
        key,
        item,
        qty: trim(round(addQty, 3)),
        // A medicine sold by the strip starts in strips; one tap switches to tablets. A weighed or
        // counted quantity (scale, typed qty) is in stock units.
        unit:
            item.pack_size && qty === undefined && !item.scale_qty
                ? 'pack'
                : 'base',
        rate: trim(priceFor(bill.value.priceList, item.id, item.price)),
        discount_pct: '',
    });
    flash(key);
}

const flashed = ref<string | null>(null);
function flash(key: string): void {
    flashed.value = key;
    setTimeout(() => (flashed.value = null), 600);
    nextTick(() =>
        document
            .querySelector(`[data-line="${key}"]`)
            ?.scrollIntoView({ block: 'nearest' }),
    );
}

function step(line: Line, delta: number): void {
    const next = round(Number(line.qty) + delta, 3);
    if (next <= 0) {
        removeLine(line);
        return;
    }
    line.qty = trim(next);
}

function removeLine(line: Line): void {
    bill.value.lines = bill.value.lines.filter((l) => l.key !== line.key);
}

/** Stock that can be sold: for batches, only those not expired. */
const sellable = (item: Item): number =>
    item.track_batches && item.batches
        ? item.batches.reduce((sum, b) => sum + Number(b.qty), 0)
        : Number(item.stock);

const stockWarning = (line: Line) =>
    line.item.track_stock &&
    !line.item.allow_negative_stock &&
    Number(stockQty(line)) > sellable(line.item);

/** The batch each line starts from, picked by itself: nearest expiry first. */
const lineBatch = computed(() => {
    const taken = new Map<string, number>();
    const out = new Map<string, Batch | null>();
    for (const l of bill.value.lines) {
        if (!l.item.track_batches) continue;
        const skip = taken.get(l.item.id) ?? 0;
        out.set(l.key, nextBatch(l.item.batches, skip));
        taken.set(l.item.id, skip + Number(stockQty(l)));
    }
    return out;
});
const lineMrp = (line: Line): string | null =>
    lineBatch.value.get(line.key)?.mrp ?? line.item.mrp;

/* ---------- Search ---------- */
const searchInput = ref<InstanceType<typeof Input> | null>(null);
const query = ref('');
const results = ref<Item[]>([]);
/** Sizes of one group share a row; the arrow keys go through every item as shown. */
const resultEntries = computed(() => groupBySize(results.value));
const shownResults = computed(() => flattenSizes(resultEntries.value));
const flatIndex = (item: Item): number =>
    shownResults.value.findIndex((r) => r.id === item.id);
const active = ref(0);
const searching = ref(false);
let timer: ReturnType<typeof setTimeout> | undefined;
let controller: AbortController | undefined;

async function fetchItems(
    term: string,
    category?: string,
): Promise<{
    data: Item[];
    exact: boolean;
} | null> {
    // The local catalogue answers at once and works without internet.
    if (offline.catalogue.value) {
        return searchCatalogue(offline.catalogue.value, term, category) as {
            data: Item[];
            exact: boolean;
        };
    }
    controller?.abort();
    controller = new AbortController();
    searching.value = true;
    try {
        const response = await fetch(
            lookup.url({ query: { q: term, category: category || undefined } }),
            {
                headers: { Accept: 'application/json' },
                signal: controller.signal,
            },
        );
        return (await response.json()) as { data: Item[]; exact: boolean };
    } catch {
        return null;
    } finally {
        searching.value = false;
    }
}

watch(query, (term) => {
    clearTimeout(timer);
    if (!term.trim()) {
        results.value = [];
        return;
    }
    timer = setTimeout(async () => {
        const body = await fetchItems(term.trim());
        if (body && query.value === term) {
            results.value = body.data;
            active.value = 0;
        }
    }, 180);
});

/** Enter: a scanned barcode / scale label adds straight away; otherwise the highlighted result. */
async function onSearchEnter(): Promise<void> {
    const term = query.value.trim();
    if (!term) {
        if (bill.value.lines.length) openPay();
        return;
    }
    clearTimeout(timer);
    const qtyMatch = /^(\d+(?:\.\d+)?)\*(.+)$/.exec(term); // "3*SOAP" = 3 of SOAP
    const lookupTerm = qtyMatch ? qtyMatch[2] : term;
    let pick: Item | undefined = shownResults.value[active.value];
    if (!pick || /^\d{8,14}$/.test(lookupTerm) || qtyMatch) {
        const body = await fetchItems(lookupTerm);
        pick = body?.exact || body?.data.length === 1 ? body?.data[0] : pick;
        if (!pick && body?.data.length) {
            results.value = body.data;
            return;
        }
    }
    if (pick) {
        addItem(pick, qtyMatch ? qtyMatch[1] : undefined);
        query.value = '';
        results.value = [];
    } else {
        notFound.value = term;
        setTimeout(() => (notFound.value = ''), 2500);
    }
}
const notFound = ref('');

function onSearchKey(event: KeyboardEvent): void {
    if (event.key === 'ArrowDown') {
        event.preventDefault();
        active.value = Math.min(
            active.value + 1,
            shownResults.value.length - 1,
        );
    } else if (event.key === 'ArrowUp') {
        event.preventDefault();
        active.value = Math.max(active.value - 1, 0);
    } else if (event.key === 'Escape') {
        query.value = '';
    }
}

function pickResult(item: Item): void {
    addItem(item);
    query.value = '';
    results.value = [];
    focusSearch();
}

function focusSearch(): void {
    nextTick(() =>
        document
            .querySelector<HTMLInputElement>('[data-test="bill-search"]')
            ?.focus(),
    );
}

/* ---------- Simple mode tiles ---------- */
const category = ref('');
const tileItems = ref<Item[]>(props.tiles);
/** One tile per product with sizes; tapping it shows the sizes to choose from. */
const tileEntries = computed(() => groupBySize(tileItems.value));
const openSizes = ref<string | null>(null);
const openSizeGroup = computed(() => {
    const entry = tileEntries.value.find(
        (e) => e.kind === 'group' && e.id === openSizes.value,
    );
    return entry?.kind === 'group' ? entry : null;
});
function pickTileSize(item: Item): void {
    addItem(item);
    openSizes.value = null;
}
watch(category, async (c) => {
    openSizes.value = null;
    if (!c) {
        tileItems.value = props.tiles;
        return;
    }
    const body = await fetchItems('', c);
    tileItems.value = body?.data ?? [];
});

/* ---------- Customer ---------- */
const customerOpen = ref(false);
const customerQuery = ref('');
const customerResults = ref<Customer[]>([]);
let customerTimer: ReturnType<typeof setTimeout> | undefined;
watch(customerQuery, (term) => {
    clearTimeout(customerTimer);
    customerTimer = setTimeout(async () => {
        if (offline.catalogue.value) {
            customerResults.value = searchCustomers(
                offline.catalogue.value,
                term,
            );
            return;
        }
        try {
            const response = await fetch(
                customersRoute.url({ query: { q: term } }),
                { headers: { Accept: 'application/json' } },
            );
            customerResults.value = (
                (await response.json()) as { data: Customer[] }
            ).data;
        } catch {
            customerResults.value = [];
        }
    }, 200);
});
function openCustomer(): void {
    customerQuery.value = '';
    customerOpen.value = true;
    customerQuery.value = ' ';
    nextTick(() => (customerQuery.value = ''));
}
function chooseCustomer(c: Customer | null): void {
    bill.value.customer = c;
    if (c) {
        bill.value.customerName = '';
        bill.value.customerPhone = c.phone ?? '';
    }
    customerOpen.value = false;
    void applyPriceList(c);
}

/** Where the customer's price list comes from: the local catalogue, else the server. */
async function findPriceList(id: string): Promise<PriceList | null> {
    const cat = offline.catalogue.value;
    const local = cat?.priceLists?.find((l) => l.id === id);
    if (local) return local;
    try {
        const response = await fetch(priceListRoute.url(id), {
            headers: { Accept: 'application/json' },
        });
        if (!response.ok) return null;
        return ((await response.json()) as { data: PriceList | null }).data;
    } catch {
        return null;
    }
}

/**
 * Bill at the customer's rates: every line still at the old rate moves to the new one (a rate a
 * manager typed in is left alone), and items added later get it too.
 */
async function applyPriceList(c: Customer | null): Promise<void> {
    const list = c?.price_list_id ? await findPriceList(c.price_list_id) : null;
    if (bill.value.customer?.id !== c?.id) return; // changed again meanwhile
    reprice(bill.value.lines, bill.value.priceList, list);
    bill.value.priceList = list;
}

/* ---------- Hold / resume ---------- */
const heldOpen = ref(false);
function holdBill(): void {
    if (!bill.value.lines.length) return;
    held.value.unshift({ ...bill.value, heldAt: new Date().toISOString() });
    bill.value = blankBill();
    focusSearch();
}
function resume(h: Held): void {
    if (bill.value.lines.length) {
        held.value.unshift({ ...bill.value, heldAt: new Date().toISOString() });
    }
    held.value = held.value.filter((x) => x.id !== h.id);
    const { heldAt: _ignored, ...rest } = h;
    void _ignored;
    bill.value = rest;
    heldOpen.value = false;
    focusSearch();
}
function dropHeld(h: Held): void {
    held.value = held.value.filter((x) => x.id !== h.id);
}
function clearBill(): void {
    bill.value = blankBill();
    errors.value = {};
    focusSearch();
}

/* ---------- Payment ---------- */
const payOpen = ref(false);
const payments = ref<Payment[]>([]);
const cashMethod = computed(
    () =>
        props.paymentMethods.find((m) => m.kind === 'cash') ??
        props.paymentMethods[0],
);
const methodOf = (id: string) => props.paymentMethods.find((m) => m.id === id);
const tendered = computed(() =>
    round(payments.value.reduce((a, p) => a + (Number(p.amount) || 0), 0)),
);
const change = computed(() => Math.max(round(tendered.value - total.value), 0));
const unpaid = computed(() => Math.max(round(total.value - tendered.value), 0));
const upiRow = computed(() =>
    props.store.has_upi
        ? payments.value.find(
              (p) =>
                  methodOf(p.payment_method_id)?.kind === 'upi' &&
                  Number(p.amount) > 0,
          )
        : undefined,
);

function openPay(): void {
    if (!bill.value.lines.length || !props.counter) return;
    errors.value = {};
    payments.value = [
        {
            payment_method_id: cashMethod.value?.id ?? '',
            amount: String(total.value),
            reference: '',
        },
    ];
    payOpen.value = true;
    nextTick(() =>
        document
            .querySelector<HTMLInputElement>('[data-pay-amount="0"]')
            ?.select(),
    );
}

function setMethod(index: number, method: Method): void {
    payments.value[index].payment_method_id = method.id;
}
function addSplit(): void {
    const upi = props.paymentMethods.find((m) => m.kind === 'upi');
    const other = props.paymentMethods.find(
        (m) => m.id !== payments.value[0]?.payment_method_id,
    );
    payments.value.push({
        payment_method_id: (upi ?? other ?? props.paymentMethods[0]).id,
        amount: String(unpaid.value || ''),
        reference: '',
    });
}
const noteSteps = computed(() => {
    const t0 = total.value;
    const set = new Set<number>([t0]);
    for (const note of [10, 50, 100, 200, 500, 2000]) {
        const up = Math.ceil(t0 / note) * note;
        if (up > t0) set.add(up);
    }
    return Array.from(set)
        .sort((a, b) => a - b)
        .slice(0, 5);
});

/* ---------- Save ---------- */
const saving = ref(false);
const errors = ref<Record<string, string>>({});
const saved = ref<SavedSale | null>(null);
const firstError = computed(() => Object.values(errors.value)[0]);

function save(): void {
    if (saving.value) return;
    // Offline, server unreachable, or older bills still waiting: this bill joins the queue.
    if (offline.useQueue.value) {
        void saveOffline();
        return;
    }
    saving.value = true;
    errors.value = {};
    const b = bill.value;
    router.post(
        storeSale(),
        {
            id: b.id,
            mode: mode.value,
            customer_id: b.customer?.id ?? null,
            customer_name: b.customer ? null : b.customerName || null,
            customer_phone: b.customerPhone || null,
            bill_discount: b.billDiscount || 0,
            notes: b.notes || null,
            items: b.lines.map((l) => ({
                product_id: l.item.id,
                qty: l.qty,
                unit: l.unit ?? 'base',
                rate: l.rate,
                discount_pct: l.discount_pct || 0,
            })),
            payments: payments.value
                .filter((p) => Number(p.amount) > 0)
                .map((p) => ({
                    payment_method_id: p.payment_method_id,
                    amount: p.amount,
                    reference: p.reference || null,
                })),
        },
        {
            preserveScroll: true,
            preserveState: true,
            onFlash: (data) => {
                const sale = (data as { sale?: SavedSale }).sale;
                if (sale && sale.id === b.id) {
                    saved.value = sale;
                    payOpen.value = false;
                    bill.value = blankBill();
                    void offline.noteOnlineNumber(sale.number);
                }
            },
            onError: (e) => (errors.value = e as Record<string, string>),
            // The connection dropped: keep the bill (same id) in the queue instead.
            onNetworkError: () => {
                offline.markUnreachable();
                saving.value = false;
                void saveOffline();
                return false;
            },
            onFinish: () => (saving.value = false),
        },
    );
}

const lastReceipt = ref<OfflineReceipt | null>(null);

/** Make the bill on this counter: number it, print it, and queue it for the server. */
async function saveOffline(): Promise<void> {
    if (saving.value) return;
    errors.value = {};
    const cat = offline.catalogue.value;
    if (!cat) {
        errors.value = {
            sale: t(
                'This counter has not downloaded its items yet. Connect to the internet once, then it can bill offline.',
            ),
        };
        return;
    }
    const now = new Date();
    if (
        cat.store.licence_expires_on &&
        now.toLocaleDateString('en-CA') > cat.store.licence_expires_on
    ) {
        errors.value = {
            sale: t('The licence has ended. Connect to the internet to renew.'),
        };
        return;
    }
    const b = bill.value;
    if (unpaid.value > 0 && !b.customer) {
        errors.value = {
            customer_id: t(
                'Choose a customer to give credit (:amount unpaid).',
                { amount: money(unpaid.value) },
            ),
        };
        return;
    }
    // Change only comes out of cash (as on the server).
    const rows = payments.value
        .filter((p) => Number(p.amount) > 0)
        .map((p) => ({
            ...p,
            amount: Number(p.amount),
            kind: methodOf(p.payment_method_id)?.kind ?? 'other',
        }));
    const cash = rows
        .filter((r) => r.kind === 'cash')
        .reduce((a, r) => a + r.amount, 0);
    if (change.value > cash + 0.001) {
        errors.value = {
            payments: t(
                'Only cash can be more than the bill. Lower the UPI / card amount.',
            ),
        };
        return;
    }

    saving.value = true;
    try {
        const number = await offline.nextNumber(now);
        if (!number) {
            errors.value = {
                sale: t(
                    'This counter has no bill series yet. Connect to the internet once.',
                ),
            };
            return;
        }
        let left = change.value;
        for (let i = rows.length - 1; i >= 0 && left > 0; i--) {
            if (rows[i].kind !== 'cash') continue;
            const take = Math.min(rows[i].amount, left);
            rows[i].amount = round(rows[i].amount - take);
            left = round(left - take);
        }
        const kept = rows.filter((r) => r.amount > 0);
        const totals = calc.value.totals;

        const payload = {
            id: b.id,
            number,
            sold_at: now.toISOString(),
            grand_total: totals.grandTotal,
            // Who made it: the bill may be sent later under someone else's login.
            user_id:
                (page.props.auth.user as { id?: number } | null)?.id ?? null,
            // When the prices used were made by the server (a price may have changed since).
            catalogue_at: cat.version,
            mode: mode.value,
            customer_id: b.customer?.id ?? null,
            customer_name: b.customer ? null : b.customerName || null,
            customer_phone: b.customerPhone || null,
            bill_discount: b.billDiscount || 0,
            notes: b.notes || null,
            items: b.lines.map((l) => ({
                product_id: l.item.id,
                qty: l.qty,
                unit: l.unit ?? 'base',
                rate: l.rate,
                discount_pct: l.discount_pct || 0,
            })),
            payments: payments.value
                .filter((p) => Number(p.amount) > 0)
                .map((p) => ({
                    payment_method_id: p.payment_method_id,
                    amount: p.amount,
                    reference: p.reference || null,
                })),
        };

        lastReceipt.value = {
            store: cat.store,
            number,
            soldAt: now,
            counter: props.counter?.code ?? '',
            cashier:
                (page.props.auth.user as { name?: string } | null)?.name ??
                null,
            customer: {
                name: b.customer?.name ?? (b.customerName || null),
                phone: b.customerPhone || b.customer?.phone || null,
                gstin: b.customer?.gstin ?? null,
            },
            isInterstate: isInterstate.value,
            lines: b.lines.map((l, i) => {
                const r = calc.value.lines[i];
                return {
                    name: l.item.name,
                    name_ta: l.item.name_ta,
                    qty: Number(stockQty(l)),
                    qtyText: packLabel(
                        stockQty(l),
                        factorOf(l.unit, l.item.pack_size),
                        l.item.unit,
                        l.item.pack_unit,
                    ),
                    rate: Number(l.rate),
                    rateUnit: l.item.price_unit ?? null,
                    mrp: l.item.mrp ? Number(l.item.mrp) : null,
                    total: r.total,
                    discount: r.discount,
                    discountPct: Number(l.discount_pct || 0),
                    gst: Number(l.item.gst_rate),
                    taxable: r.taxable,
                    tax: r.tax,
                };
            }),
            totals: {
                items: totals.items,
                qty: totals.qty,
                gross: totals.gross,
                discount: round(totals.lineDiscount + totals.billDiscount),
                roundOff: totals.roundOff,
                grandTotal: totals.grandTotal,
            },
            payments: kept.map((r) => ({
                name: methodOf(r.payment_method_id)?.name ?? r.kind,
                amount: r.amount,
            })),
            tendered: tendered.value,
            change: change.value,
            balance: unpaid.value,
        };

        await offline.queue(
            {
                id: b.id,
                storeId: storeKey.value,
                createdAt: now.toISOString(),
                payload,
                number,
                total: totals.grandTotal,
            },
            b.lines.map((l) => ({ id: l.item.id, qty: Number(stockQty(l)) })),
        );

        saved.value = {
            id: b.id,
            number,
            grand_total: String(totals.grandTotal),
            paid_amount: String(round(totals.grandTotal - unpaid.value)),
            change_returned: String(change.value),
            balance_due: String(unpaid.value),
            customer_phone: b.customerPhone || null,
            print_url: '',
            share_url: '',
            offline: true,
        };
        payOpen.value = false;
        bill.value = blankBill();
    } finally {
        saving.value = false;
    }
}

function newBill(): void {
    saved.value = null;
    focusSearch();
}

function printSaved(sale: SavedSale): void {
    if (sale.offline) {
        if (lastReceipt.value?.number === sale.number)
            printReceipt(lastReceipt.value);
        return;
    }
    window.open(sale.print_url, '_blank', 'noopener,width=420,height=640');
}

const shareText = (s: SavedSale) =>
    t(
        'Thank you for shopping at :store. Bill :number: :amount. View your bill: :url',
        {
            store: props.store.name,
            number: s.number,
            amount: money(s.grand_total),
            url: s.share_url,
        },
    );

/* ---------- Keyboard ---------- */
function onKey(event: KeyboardEvent): void {
    if (event.key === 'F2') {
        event.preventDefault();
        focusSearch();
    } else if (event.key === 'F8') {
        event.preventDefault();
        holdBill();
    } else if (
        event.key === 'F12' ||
        (event.key === 'Enter' && event.ctrlKey)
    ) {
        event.preventDefault();
        if (payOpen.value) save();
        else openPay();
    } else if (event.key === 'Enter' && saved.value && !payOpen.value) {
        event.preventDefault();
        newBill();
    }
}
onMounted(() => {
    window.addEventListener('keydown', onKey);
    focusSearch();
    void keepBillingOffline();
});
onBeforeUnmount(() => {
    window.removeEventListener('keydown', onKey);
    clearTimeout(timer);
    clearTimeout(customerTimer);
    controller?.abort();
});

const modes: { key: Mode; label: string; hint: string }[] = [
    { key: 'simple', label: 'Simple', hint: 'Big buttons for touch screens' },
    { key: 'quick', label: 'Quick', hint: 'Scan or type, then pay' },
    { key: 'expert', label: 'Expert', hint: 'Edit rates, discounts and GST' },
];
const canEditPrices = computed(
    () => props.canChangePrice && mode.value === 'expert',
);
const qtyText = (v: string | number, d: number) =>
    formatQuantity(v, Number(v) % 1 === 0 ? 0 : Math.max(d, 1));
</script>

<template>
    <Head :title="t('New bill')" />

    <!-- Not a counter -->
    <div
        v-if="!counter"
        class="mx-auto flex w-full max-w-xl flex-col items-center gap-4 p-8 text-center"
    >
        <MonitorSmartphone class="size-12 text-muted-foreground" />
        <h1 class="text-2xl font-extrabold">
            {{ t('This browser is not a billing counter') }}
        </h1>
        <p class="text-muted-foreground">
            {{
                t(
                    'Bills get their number from the counter (A, B, C…). Register this browser as a counter of :store and approve it first.',
                    { store: store.name },
                )
            }}
        </p>
        <Button v-if="canManageCounters" as-child
            ><Link :href="countersIndex()">{{
                t('Open counters')
            }}</Link></Button
        >
        <p v-else class="text-sm text-muted-foreground">
            {{ t('Ask your manager to approve this browser.') }}
        </p>
    </div>

    <div
        v-else
        class="flex min-h-[calc(100svh-4rem)] flex-col gap-3 p-3 md:p-4 lg:flex-row"
    >
        <!-- Left: item entry + lines -->
        <section class="flex min-w-0 flex-1 flex-col gap-3">
            <div
                v-if="
                    offline.needsLogin.value ||
                    offline.lastSync.value?.problem ||
                    offline.lastSync.value?.held.length ||
                    offline.lastSync.value?.discarded.length ||
                    offline.lastSync.value?.renumbered.length
                "
                class="flex flex-wrap items-center gap-2 rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:border-amber-500/40 dark:bg-amber-500/10 dark:text-amber-200"
                data-test="sync-notice"
            >
                <CloudOff class="size-4 shrink-0" />
                <span v-if="offline.needsLogin.value">{{
                    t(
                        "Waiting bills can't be sent: log in again on this counter.",
                    )
                }}</span>
                <template v-else>
                    <span
                        v-if="offline.lastSync.value?.problem === 'forbidden'"
                        >{{
                            t(
                                "Waiting bills can't be sent: this login may no longer bill here. Ask your manager.",
                            )
                        }}</span
                    >
                    <span v-else-if="offline.lastSync.value?.problem">{{
                        t(
                            "Some waiting bills couldn't be sent because of a server problem. They will be tried again.",
                        )
                    }}</span>
                    <span v-if="offline.lastSync.value?.discarded.length">{{
                        t(
                            ':count waiting bills had been discarded by a manager and were not saved.',
                            { count: offline.lastSync.value.discarded.length },
                        )
                    }}</span>
                    <span v-if="offline.lastSync.value?.held.length">{{
                        t(":count offline bills need a manager's check.", {
                            count: offline.lastSync.value.held.length,
                        })
                    }}</span>
                    <span
                        v-for="r in offline.lastSync.value?.renumbered ?? []"
                        :key="r.id ?? r.number"
                        >{{
                            t('Bill printed as :printed is saved as :number.', {
                                printed: r.printed_number ?? '',
                                number: r.number ?? '',
                            })
                        }}</span
                    >
                    <Link
                        v-if="canReview"
                        :href="reviewRoute()"
                        class="font-semibold underline"
                        >{{ t('Review') }}</Link
                    >
                </template>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <span
                    class="rounded-lg bg-primary px-2.5 py-1 text-sm font-bold text-primary-foreground"
                    :title="counter.name"
                    >{{ t('Counter') }} {{ counter.code }}</span
                >
                <button
                    v-if="offline.supported"
                    type="button"
                    class="flex items-center gap-1.5 rounded-lg border px-2.5 py-1 text-xs font-semibold"
                    :class="
                        offline.useQueue.value
                            ? 'border-amber-300 bg-amber-50 text-amber-900 dark:border-amber-500/40 dark:bg-amber-500/10 dark:text-amber-200'
                            : 'bg-card text-muted-foreground'
                    "
                    :title="
                        offline.catalogueAt.value
                            ? t('Items updated :when', {
                                  when: formatDateTime(
                                      offline.catalogueAt.value.toISOString(),
                                      locale,
                                  ),
                              })
                            : t('Items not downloaded yet')
                    "
                    data-test="offline-status"
                    @click="offline.sync(true)"
                >
                    <CloudOff
                        v-if="!offline.online.value || !offline.reachable.value"
                        class="size-3.5"
                    />
                    <RefreshCw
                        v-else
                        class="size-3.5"
                        :class="offline.syncing.value ? 'animate-spin' : ''"
                    />
                    <template v-if="offline.syncing.value">{{
                        t('Sending…')
                    }}</template>
                    <template
                        v-else-if="
                            !offline.online.value || !offline.reachable.value
                        "
                        >{{ t('Offline') }}</template
                    >
                    <template v-else>{{ t('Online') }}</template>
                    <span
                        v-if="offline.waiting.value.length"
                        class="rounded-full bg-amber-200/70 px-1.5 text-amber-900"
                        data-test="offline-waiting"
                    >
                        {{
                            t(':count waiting', {
                                count: offline.waiting.value.length,
                            })
                        }}
                    </span>
                </button>
                <div
                    class="flex rounded-lg border bg-card p-0.5"
                    role="tablist"
                    :aria-label="t('Billing screen')"
                >
                    <button
                        v-for="m in modes"
                        :key="m.key"
                        type="button"
                        role="tab"
                        :aria-selected="mode === m.key"
                        :title="t(m.hint)"
                        class="rounded-md px-3 py-1 text-sm font-semibold"
                        :class="
                            mode === m.key
                                ? 'bg-primary/10 text-primary'
                                : 'text-muted-foreground hover:text-foreground'
                        "
                        :data-test="`mode-${m.key}`"
                        @click="mode = m.key"
                    >
                        {{ t(m.label) }}
                    </button>
                </div>
                <div class="ml-auto flex gap-2">
                    <Button
                        variant="outline"
                        size="sm"
                        :disabled="!held.length"
                        data-test="held-bills"
                        @click="heldOpen = true"
                        ><PauseCircle class="size-4" />{{ t('Held') }}
                        <span
                            v-if="held.length"
                            class="rounded-full bg-saffron/15 px-1.5 text-xs text-saffron"
                            >{{ held.length }}</span
                        ></Button
                    >
                    <Button
                        variant="outline"
                        size="sm"
                        :disabled="!bill.lines.length"
                        :title="'F8'"
                        @click="holdBill"
                        >{{ t('Hold') }}</Button
                    >
                    <Button
                        variant="ghost"
                        size="sm"
                        :disabled="!bill.lines.length"
                        @click="clearBill"
                        ><X class="size-4" />{{ t('Clear') }}</Button
                    >
                </div>
            </div>

            <!-- Search -->
            <div class="relative">
                <Search
                    class="pointer-events-none absolute top-1/2 left-3 size-5 -translate-y-1/2 text-muted-foreground"
                />
                <Input
                    ref="searchInput"
                    v-model="query"
                    type="search"
                    autocomplete="off"
                    class="h-12 pl-10 text-base"
                    :placeholder="t('Scan barcode or type item name (F2)')"
                    data-test="bill-search"
                    @keydown="onSearchKey"
                    @keydown.enter.prevent="onSearchEnter"
                />
                <p
                    v-if="notFound"
                    class="absolute top-full z-30 mt-1 rounded-md bg-destructive px-3 py-1.5 text-sm text-white"
                >
                    {{ t('No item for :code', { code: notFound }) }}
                </p>
                <ul
                    v-if="query && results.length"
                    role="listbox"
                    class="absolute z-30 mt-1 max-h-96 w-full overflow-y-auto rounded-lg border bg-popover p-1 shadow-lg"
                >
                    <template
                        v-for="entry in resultEntries"
                        :key="entry.kind === 'item' ? entry.item.id : entry.id"
                    >
                        <li
                            v-if="entry.kind === 'item'"
                            role="option"
                            :aria-selected="flatIndex(entry.item) === active"
                            class="flex cursor-pointer items-center justify-between gap-3 rounded-md px-3 py-2"
                            :class="
                                flatIndex(entry.item) === active
                                    ? 'bg-accent'
                                    : ''
                            "
                            @mousedown.prevent="pickResult(entry.item)"
                            @mouseenter="active = flatIndex(entry.item)"
                        >
                            <span class="min-w-0">
                                <span class="block truncate font-semibold">{{
                                    label(entry.item)
                                }}</span>
                                <span class="text-xs text-muted-foreground"
                                    >{{ entry.item.code }}
                                    <template v-if="entry.item.track_stock">
                                        · {{ t('Stock') }}
                                        {{
                                            qtyText(
                                                entry.item.stock,
                                                entry.item.decimals,
                                            )
                                        }}
                                        {{ entry.item.unit }}</template
                                    ><template v-if="entry.item.drug_schedule">
                                        ·
                                        <span
                                            class="font-semibold text-saffron"
                                            >{{
                                                t('Schedule :s', {
                                                    s: entry.item.drug_schedule,
                                                })
                                            }}</span
                                        ></template
                                    ></span
                                >
                                <span
                                    v-if="entry.item.composition"
                                    class="block truncate text-xs text-muted-foreground"
                                    data-test="composition"
                                    >{{ entry.item.composition }}</span
                                >
                            </span>
                            <span class="shrink-0 font-semibold tabular-nums">{{
                                money(entry.item.price)
                            }}</span>
                        </li>
                        <!-- Sizes of one product: a button per size -->
                        <li
                            v-else
                            class="rounded-md px-3 py-2"
                            data-test="size-group"
                        >
                            <span class="block truncate font-semibold">{{
                                label(entry)
                            }}</span>
                            <span
                                v-if="entry.items[0]?.composition"
                                class="block truncate text-xs text-muted-foreground"
                                >{{ entry.items[0].composition }}</span
                            >
                            <span class="mt-1.5 flex flex-wrap gap-1.5">
                                <button
                                    v-for="size in entry.items"
                                    :key="size.id"
                                    type="button"
                                    role="option"
                                    :aria-selected="flatIndex(size) === active"
                                    class="flex items-baseline gap-1.5 rounded-lg border px-2.5 py-1.5 text-sm"
                                    :class="
                                        flatIndex(size) === active
                                            ? 'border-primary bg-primary/10'
                                            : 'bg-card'
                                    "
                                    data-test="size-option"
                                    @mousedown.prevent="pickResult(size)"
                                    @mouseenter="active = flatIndex(size)"
                                >
                                    <span class="font-semibold">{{
                                        size.size
                                    }}</span>
                                    <span class="tabular-nums">{{
                                        money(size.price)
                                    }}</span>
                                    <span
                                        v-if="size.track_stock"
                                        class="text-xs text-muted-foreground"
                                        >({{
                                            qtyText(size.stock, size.decimals)
                                        }})</span
                                    >
                                </button>
                            </span>
                        </li>
                    </template>
                </ul>
            </div>

            <!-- Simple mode: tiles -->
            <div v-if="mode === 'simple'" class="flex flex-col gap-2">
                <div class="flex gap-2 overflow-x-auto pb-1">
                    <button
                        type="button"
                        class="shrink-0 rounded-full border px-3 py-1 text-sm font-semibold"
                        :class="
                            !category
                                ? 'border-primary bg-primary/10 text-primary'
                                : 'bg-card'
                        "
                        @click="category = ''"
                    >
                        {{ t('Favourites') }}
                    </button>
                    <button
                        v-for="c in categories"
                        :key="c.id"
                        type="button"
                        class="shrink-0 rounded-full border px-3 py-1 text-sm font-semibold"
                        :class="
                            category === c.id
                                ? 'border-primary bg-primary/10 text-primary'
                                : 'bg-card'
                        "
                        @click="category = c.id"
                    >
                        {{ label(c) }}
                    </button>
                </div>
                <div
                    v-if="openSizeGroup"
                    class="flex flex-wrap items-center gap-2 rounded-xl border border-primary/40 bg-primary/5 p-2"
                    data-test="tile-sizes"
                >
                    <span class="text-sm font-semibold">{{
                        label(openSizeGroup)
                    }}</span>
                    <button
                        v-for="size in openSizeGroup.items"
                        :key="size.id"
                        type="button"
                        class="flex items-baseline gap-1.5 rounded-lg border bg-card px-3 py-2 text-sm shadow-xs active:scale-[0.98]"
                        data-test="tile-size"
                        @click="pickTileSize(size)"
                    >
                        <span class="font-semibold">{{ size.size }}</span>
                        <span class="font-bold text-primary tabular-nums">{{
                            money(size.price)
                        }}</span>
                    </button>
                </div>
                <div
                    class="grid max-h-[42svh] grid-cols-3 gap-2 overflow-y-auto sm:grid-cols-4 xl:grid-cols-6"
                >
                    <template
                        v-for="entry in tileEntries"
                        :key="entry.kind === 'item' ? entry.item.id : entry.id"
                    >
                        <button
                            v-if="entry.kind === 'item'"
                            type="button"
                            class="flex min-h-20 flex-col justify-between rounded-xl border bg-card p-2.5 text-left shadow-xs active:scale-[0.98]"
                            data-test="tile"
                            @click="addItem(entry.item)"
                        >
                            <span
                                class="line-clamp-2 text-sm leading-tight font-semibold"
                                >{{ label(entry.item) }}</span
                            >
                            <span
                                class="text-sm font-bold text-primary tabular-nums"
                                >{{ money(entry.item.price) }}
                                <span
                                    class="text-xs font-normal text-muted-foreground"
                                    >/
                                    {{
                                        entry.item.price_unit || entry.item.unit
                                    }}</span
                                ></span
                            >
                        </button>
                        <button
                            v-else
                            type="button"
                            class="flex min-h-20 flex-col justify-between rounded-xl border bg-card p-2.5 text-left shadow-xs active:scale-[0.98]"
                            :class="
                                openSizes === entry.id
                                    ? 'border-primary ring-2 ring-primary/30'
                                    : ''
                            "
                            data-test="tile-group"
                            @click="
                                openSizes =
                                    openSizes === entry.id ? null : entry.id
                            "
                        >
                            <span
                                class="line-clamp-2 text-sm leading-tight font-semibold"
                                >{{ label(entry) }}</span
                            >
                            <span class="text-xs text-muted-foreground">{{
                                t(':count sizes', {
                                    count: String(entry.items.length),
                                })
                            }}</span>
                        </button>
                    </template>
                    <p
                        v-if="!tileItems.length"
                        class="col-span-full py-6 text-center text-sm text-muted-foreground"
                    >
                        {{
                            t(
                                'No items here. Mark products as "Highlight" to show them as favourites.',
                            )
                        }}
                    </p>
                </div>
            </div>

            <!-- Lines -->
            <div
                class="flex-1 overflow-x-auto rounded-xl border bg-card shadow-xs"
            >
                <div
                    v-if="!bill.lines.length"
                    class="flex h-full min-h-48 flex-col items-center justify-center gap-2 p-8 text-center text-muted-foreground"
                >
                    <ShoppingCart class="size-10" />
                    <p>{{ t('Scan or search an item to start the bill.') }}</p>
                    <p class="text-xs">
                        {{
                            t('Tip: type 3*soap to add 3 at once. F12 to pay.')
                        }}
                    </p>
                </div>
                <div v-else class="max-h-[60svh] overflow-y-auto">
                    <table class="w-full text-sm">
                        <thead
                            class="sticky top-0 bg-muted/80 text-left text-xs tracking-wide text-muted-foreground uppercase backdrop-blur"
                        >
                            <tr>
                                <th class="px-3 py-2">{{ t('Item') }}</th>
                                <th class="px-3 py-2 text-center">
                                    {{ t('Qty') }}
                                </th>
                                <th
                                    class="hidden px-3 py-2 text-right sm:table-cell"
                                >
                                    {{ t('Rate') }}
                                </th>
                                <th
                                    v-if="mode === 'expert'"
                                    class="px-3 py-2 text-right"
                                >
                                    {{ t('Disc %') }}
                                </th>
                                <th
                                    v-if="
                                        mode === 'expert' &&
                                        store.is_tax_invoice
                                    "
                                    class="px-3 py-2 text-right"
                                >
                                    GST
                                </th>
                                <th class="px-3 py-2 text-right">
                                    {{ t('Amount') }}
                                </th>
                                <th class="w-8"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y">
                            <tr
                                v-for="(line, i) in bill.lines"
                                :key="line.key"
                                :data-line="line.key"
                                class="transition-colors"
                                :class="
                                    flashed === line.key ? 'bg-primary/10' : ''
                                "
                            >
                                <td class="px-3 py-2">
                                    <p class="font-semibold">
                                        {{ label(line.item) }}
                                    </p>
                                    <p class="text-xs text-muted-foreground">
                                        {{ line.item.code }}
                                        <span class="sm:hidden">
                                            · {{ money(line.rate)
                                            }}<template
                                                v-if="line.item.price_unit"
                                                >/{{
                                                    line.item.price_unit
                                                }}</template
                                            ></span
                                        >
                                        <template
                                            v-if="
                                                lineMrp(line) &&
                                                Number(lineMrp(line)) >
                                                    Number(line.rate)
                                            "
                                        >
                                            · MRP
                                            {{
                                                money(lineMrp(line) ?? 0)
                                            }}</template
                                        >
                                        <template
                                            v-if="
                                                lineBatch.get(line.key)
                                                    ?.batch_no
                                            "
                                        >
                                            · {{ t('Batch') }}
                                            {{
                                                lineBatch.get(line.key)
                                                    ?.batch_no
                                            }}
                                            <template
                                                v-if="
                                                    lineBatch.get(line.key)
                                                        ?.expiry_date
                                                "
                                                >· {{ t('Exp') }}
                                                {{
                                                    expiryText(
                                                        lineBatch.get(line.key)
                                                            ?.expiry_date,
                                                    )
                                                }}</template
                                            >
                                        </template>
                                        <span
                                            v-if="stockWarning(line)"
                                            class="font-semibold text-destructive"
                                        >
                                            ·
                                            {{
                                                t('only :qty in stock', {
                                                    qty: qtyText(
                                                        String(
                                                            sellable(line.item),
                                                        ),
                                                        line.item.decimals,
                                                    ),
                                                })
                                            }}</span
                                        >
                                    </p>
                                    <p
                                        v-if="
                                            errors[`items.${i}.rate`] ||
                                            errors[`items.${i}.qty`]
                                        "
                                        class="text-xs text-destructive"
                                    >
                                        {{
                                            errors[`items.${i}.rate`] ??
                                            errors[`items.${i}.qty`]
                                        }}
                                    </p>
                                </td>
                                <td class="px-1 py-2">
                                    <div
                                        class="flex items-center justify-center gap-1"
                                    >
                                        <Button
                                            variant="outline"
                                            size="icon"
                                            class="size-8"
                                            :aria-label="t('Less')"
                                            @click="step(line, -1)"
                                            ><Minus class="size-3.5"
                                        /></Button>
                                        <Input
                                            v-model="line.qty"
                                            inputmode="decimal"
                                            class="h-8 w-12 px-1 text-center tabular-nums sm:w-16"
                                            :aria-label="t('Qty')"
                                        />
                                        <Button
                                            variant="outline"
                                            size="icon"
                                            class="size-8"
                                            :aria-label="t('More')"
                                            @click="step(line, 1)"
                                            ><Plus class="size-3.5"
                                        /></Button>
                                    </div>
                                    <div
                                        v-if="line.item.pack_size"
                                        class="mt-1 flex justify-center gap-1 text-xs"
                                        role="group"
                                        :aria-label="t('Count in')"
                                    >
                                        <button
                                            v-for="u in [
                                                'pack',
                                                'base',
                                            ] as const"
                                            :key="u"
                                            type="button"
                                            class="rounded-full border px-2 py-0.5"
                                            :class="
                                                (line.unit ?? 'base') === u
                                                    ? 'border-primary bg-primary text-primary-foreground'
                                                    : 'text-muted-foreground'
                                            "
                                            :aria-pressed="
                                                (line.unit ?? 'base') === u
                                            "
                                            :data-unit="`${i}-${u}`"
                                            @click="line.unit = u"
                                        >
                                            {{
                                                u === 'pack'
                                                    ? line.item.pack_unit
                                                    : line.item.unit
                                            }}
                                        </button>
                                    </div>
                                    <p
                                        v-else
                                        class="text-center text-xs text-muted-foreground"
                                    >
                                        {{ line.item.unit }}
                                    </p>
                                </td>
                                <td
                                    class="hidden px-3 py-2 text-right tabular-nums sm:table-cell"
                                >
                                    <Input
                                        v-if="canEditPrices"
                                        v-model="line.rate"
                                        inputmode="decimal"
                                        class="ml-auto h-8 w-24 text-right"
                                        :aria-label="t('Rate')"
                                    />
                                    <template v-else>{{
                                        money(line.rate)
                                    }}</template>
                                    <span
                                        v-if="line.item.price_unit"
                                        class="block text-xs text-muted-foreground"
                                        >/ {{ line.item.price_unit }}</span
                                    >
                                </td>
                                <td
                                    v-if="mode === 'expert'"
                                    class="px-3 py-2 text-right"
                                >
                                    <Input
                                        v-if="canChangePrice"
                                        v-model="line.discount_pct"
                                        inputmode="decimal"
                                        class="ml-auto h-8 w-16 text-right"
                                        placeholder="0"
                                        :aria-label="t('Disc %')"
                                    />
                                    <span v-else>—</span>
                                </td>
                                <td
                                    v-if="
                                        mode === 'expert' &&
                                        store.is_tax_invoice
                                    "
                                    class="px-3 py-2 text-right text-xs text-muted-foreground tabular-nums"
                                >
                                    {{ line.item.gst_rate }}%
                                    <span class="block">{{
                                        money(calc.lines[i]?.tax ?? 0)
                                    }}</span>
                                </td>
                                <td
                                    class="px-3 py-2 text-right font-semibold tabular-nums"
                                >
                                    {{ money(calc.lines[i]?.total ?? 0) }}
                                </td>
                                <td class="pr-2">
                                    <Button
                                        variant="ghost"
                                        size="icon"
                                        class="size-8 text-muted-foreground"
                                        :aria-label="t('Remove')"
                                        @click="removeLine(line)"
                                        ><Trash2 class="size-4"
                                    /></Button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </section>

        <!-- Right: customer + totals + pay -->
        <aside
            class="flex w-full flex-col gap-3 lg:sticky lg:top-3 lg:w-80 lg:self-start xl:w-96"
        >
            <div class="rounded-xl border bg-card p-3 shadow-xs">
                <button
                    v-if="!bill.customer"
                    type="button"
                    class="flex w-full items-center gap-2 text-left text-sm"
                    data-test="add-customer"
                    @click="openCustomer"
                >
                    <UserPlus class="size-4 text-primary" />
                    <span class="font-semibold">{{
                        bill.customerName || t('Walk-in customer')
                    }}</span>
                    <span class="ml-auto text-xs text-primary">{{
                        t('Add customer')
                    }}</span>
                </button>
                <div v-else class="flex items-start gap-2 text-sm">
                    <UserRound class="mt-0.5 size-4 text-primary" />
                    <div class="min-w-0 flex-1">
                        <p class="font-semibold">{{ bill.customer.name }}</p>
                        <p class="text-xs text-muted-foreground">
                            {{ bill.customer.phone ?? bill.customer.code }}
                            <template
                                v-if="Number(bill.customer.due_amount) > 0"
                            >
                                ·
                                <span class="text-saffron">{{
                                    t('owes :amount', {
                                        amount: money(bill.customer.due_amount),
                                    })
                                }}</span></template
                            >
                        </p>
                        <p
                            v-if="bill.priceList"
                            class="mt-1 inline-flex items-center gap-1 rounded-full bg-primary/10 px-2 py-0.5 text-xs font-medium text-primary"
                            data-test="price-list-chip"
                        >
                            <Tags class="size-3" aria-hidden="true" />
                            {{
                                t(':list prices', {
                                    list: bill.priceList.name,
                                })
                            }}
                        </p>
                    </div>
                    <Button
                        variant="ghost"
                        size="icon"
                        class="size-7"
                        :aria-label="t('Remove customer')"
                        @click="chooseCustomer(null)"
                        ><X class="size-4"
                    /></Button>
                </div>
            </div>

            <dl
                class="grid gap-1.5 rounded-xl border bg-card p-4 text-sm shadow-xs"
            >
                <div class="flex justify-between">
                    <dt class="text-muted-foreground">
                        {{ t(':count items', { count: calc.totals.items }) }}
                    </dt>
                    <dd class="tabular-nums">{{ money(calc.totals.gross) }}</dd>
                </div>
                <div
                    v-if="calc.totals.lineDiscount"
                    class="flex justify-between"
                >
                    <dt class="text-muted-foreground">
                        {{ t('Item discounts') }}
                    </dt>
                    <dd class="tabular-nums">
                        − {{ money(calc.totals.lineDiscount) }}
                    </dd>
                </div>
                <div
                    v-if="canChangePrice && mode !== 'simple'"
                    class="flex items-center justify-between gap-3"
                >
                    <dt>
                        <Label
                            for="bill-discount"
                            class="text-muted-foreground"
                            >{{ t('Bill discount ₹') }}</Label
                        >
                    </dt>
                    <dd>
                        <Input
                            id="bill-discount"
                            v-model="bill.billDiscount"
                            inputmode="decimal"
                            placeholder="0"
                            class="h-8 w-24 text-right tabular-nums"
                        />
                    </dd>
                </div>
                <template v-if="store.is_tax_invoice && mode === 'expert'">
                    <div class="flex justify-between">
                        <dt class="text-muted-foreground">
                            {{ t('Taxable value') }}
                        </dt>
                        <dd class="tabular-nums">
                            {{ money(calc.totals.taxable) }}
                        </dd>
                    </div>
                    <div v-if="isInterstate" class="flex justify-between">
                        <dt class="text-muted-foreground">IGST</dt>
                        <dd class="tabular-nums">
                            {{ money(calc.totals.igst) }}
                        </dd>
                    </div>
                    <div v-else class="flex justify-between">
                        <dt class="text-muted-foreground">CGST + SGST</dt>
                        <dd class="tabular-nums">
                            {{ money(calc.totals.cgst) }} +
                            {{ money(calc.totals.sgst) }}
                        </dd>
                    </div>
                </template>
                <div v-if="calc.totals.roundOff" class="flex justify-between">
                    <dt class="text-muted-foreground">{{ t('Round off') }}</dt>
                    <dd class="tabular-nums">
                        {{ money(calc.totals.roundOff) }}
                    </dd>
                </div>
                <div
                    class="mt-1 flex items-baseline justify-between border-t pt-3"
                >
                    <dt class="font-bold">{{ t('To pay') }}</dt>
                    <dd
                        class="text-3xl font-extrabold tabular-nums"
                        data-test="bill-total"
                    >
                        {{ money(total) }}
                    </dd>
                </div>
            </dl>

            <p
                v-if="firstError && !payOpen"
                class="rounded-lg border border-destructive/30 bg-destructive/5 px-3 py-2 text-sm text-destructive"
            >
                {{ firstError }}
            </p>

            <Button
                size="lg"
                class="sticky bottom-[calc(4.5rem+env(safe-area-inset-bottom))] z-20 h-14 text-lg font-bold shadow-lg md:bottom-3 lg:static lg:shadow-none"
                :disabled="!bill.lines.length"
                data-test="pay"
                @click="openPay"
                ><Banknote class="size-5" />{{ t('Pay') }} {{ money(total) }}
                <span class="text-xs font-normal opacity-70">F12</span></Button
            >
            <Link
                :href="salesIndex()"
                class="text-center text-sm text-muted-foreground hover:underline"
                >{{ t("Today's bills") }}</Link
            >
        </aside>
    </div>

    <!-- Payment dialog -->
    <Dialog v-model:open="payOpen">
        <DialogContent class="sm:max-w-lg">
            <DialogHeader>
                <DialogTitle class="flex items-baseline justify-between gap-3">
                    <span>{{ t('Payment') }}</span>
                    <span class="text-3xl font-extrabold tabular-nums">{{
                        money(total)
                    }}</span>
                </DialogTitle>
                <DialogDescription>{{
                    t(
                        'Split between cash, UPI and card if needed. Leave part unpaid for credit.',
                    )
                }}</DialogDescription>
            </DialogHeader>

            <form class="grid gap-3" @submit.prevent="save">
                <div
                    v-for="(p, i) in payments"
                    :key="i"
                    class="grid gap-2 rounded-lg border p-3"
                >
                    <div class="flex flex-wrap gap-1.5">
                        <button
                            v-for="m in paymentMethods"
                            :key="m.id"
                            type="button"
                            class="rounded-md border px-2.5 py-1 text-sm font-semibold"
                            :class="
                                p.payment_method_id === m.id
                                    ? 'border-primary bg-primary/10 text-primary'
                                    : ''
                            "
                            @click="setMethod(i, m)"
                        >
                            {{ m.name }}
                        </button>
                        <Button
                            v-if="payments.length > 1"
                            type="button"
                            variant="ghost"
                            size="icon"
                            class="ml-auto size-7"
                            :aria-label="t('Remove')"
                            @click="payments.splice(i, 1)"
                            ><X class="size-4"
                        /></Button>
                    </div>
                    <div class="flex gap-2">
                        <Input
                            v-model="p.amount"
                            inputmode="decimal"
                            class="h-11 text-right text-lg font-bold tabular-nums"
                            :data-pay-amount="i"
                            :aria-label="t('Amount')"
                        />
                        <Input
                            v-if="
                                methodOf(p.payment_method_id)?.kind !== 'cash'
                            "
                            v-model="p.reference"
                            maxlength="40"
                            class="h-11 w-36"
                            :placeholder="t('Ref no. (optional)')"
                        />
                    </div>
                    <div
                        v-if="
                            i === 0 &&
                            methodOf(p.payment_method_id)?.kind === 'cash'
                        "
                        class="flex flex-wrap gap-1.5"
                    >
                        <button
                            v-for="n in noteSteps"
                            :key="n"
                            type="button"
                            class="rounded-md bg-muted px-2.5 py-1 text-sm font-semibold tabular-nums hover:bg-muted/70"
                            @click="p.amount = String(n)"
                        >
                            {{ money(n) }}
                        </button>
                    </div>
                </div>

                <div
                    v-if="upiRow"
                    class="flex items-center gap-4 rounded-lg border bg-muted/30 p-3"
                >
                    <img
                        :src="upiQr.url({ query: { amount: upiRow.amount } })"
                        :alt="t('UPI QR code')"
                        class="size-32 rounded bg-white p-1"
                    />
                    <p class="text-sm text-muted-foreground">
                        {{
                            t(
                                'Customer scans this with any UPI app to pay :amount.',
                                { amount: money(upiRow.amount) },
                            )
                        }}
                    </p>
                </div>

                <Button
                    v-if="payments.length < 4"
                    type="button"
                    variant="outline"
                    size="sm"
                    class="justify-self-start"
                    @click="addSplit"
                    ><Plus class="size-4" />{{ t('Split payment') }}</Button
                >

                <div class="grid gap-1 rounded-lg bg-muted/40 p-3 text-sm">
                    <div class="flex justify-between">
                        <span>{{ t('Received') }}</span>
                        <span class="font-semibold tabular-nums">{{
                            money(tendered)
                        }}</span>
                    </div>
                    <div v-if="change" class="flex justify-between text-base">
                        <span class="font-bold">{{ t('Give back') }}</span>
                        <span
                            class="font-extrabold text-primary tabular-nums"
                            data-test="change"
                            >{{ money(change) }}</span
                        >
                    </div>
                    <div v-if="unpaid" class="flex justify-between">
                        <span class="font-bold text-saffron">{{
                            t('On credit')
                        }}</span>
                        <span
                            class="font-extrabold text-saffron tabular-nums"
                            >{{ money(unpaid) }}</span
                        >
                    </div>
                    <p
                        v-if="unpaid && !bill.customer"
                        class="text-xs text-saffron"
                    >
                        {{ t('Add a customer to give credit.') }}
                        <button
                            type="button"
                            class="font-semibold underline"
                            @click="openCustomer"
                        >
                            {{ t('Add customer') }}
                        </button>
                    </p>
                </div>

                <div v-if="!bill.customer" class="grid grid-cols-2 gap-2">
                    <Input
                        v-model="bill.customerName"
                        maxlength="120"
                        :placeholder="t('Customer name (optional)')"
                    />
                    <Input
                        v-model="bill.customerPhone"
                        inputmode="tel"
                        maxlength="15"
                        :placeholder="t('Mobile for WhatsApp')"
                    />
                </div>

                <p
                    v-if="firstError"
                    class="rounded-lg border border-destructive/30 bg-destructive/5 px-3 py-2 text-sm text-destructive"
                    data-test="pay-error"
                >
                    {{ firstError }}
                </p>

                <DialogFooter>
                    <Button
                        type="submit"
                        size="lg"
                        class="w-full font-bold"
                        :disabled="saving"
                        data-test="save-bill"
                        >{{ saving ? t('Saving…') : t('Save bill') }}
                        <span class="text-xs font-normal opacity-70"
                            >Ctrl+Enter</span
                        ></Button
                    >
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>

    <!-- Saved -->
    <Dialog :open="!!saved" @update:open="(v) => !v && newBill()">
        <DialogContent class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle class="flex items-center gap-2">
                    <CheckCircle2 class="size-6 text-primary" />{{
                        t('Bill saved')
                    }}
                </DialogTitle>
                <DialogDescription class="font-mono">{{
                    saved?.number
                }}</DialogDescription>
            </DialogHeader>
            <div v-if="saved" class="grid gap-2 text-center">
                <p
                    v-if="saved.offline"
                    class="flex items-center justify-center gap-2 rounded-lg bg-muted px-3 py-2 text-sm"
                    data-test="saved-offline"
                >
                    <CloudOff class="size-4 shrink-0" />{{
                        t(
                            'Saved on this counter. It goes to the server by itself when the internet is back.',
                        )
                    }}
                </p>
                <p class="text-sm text-muted-foreground">{{ t('Total') }}</p>
                <p class="text-3xl font-extrabold tabular-nums">
                    {{ money(saved.grand_total) }}
                </p>
                <p
                    v-if="Number(saved.change_returned) > 0"
                    class="rounded-lg bg-primary/10 py-2 text-lg font-bold text-primary"
                    data-test="saved-change"
                >
                    {{
                        t('Give back :amount', {
                            amount: money(saved.change_returned),
                        })
                    }}
                </p>
                <p
                    v-if="Number(saved.balance_due) > 0"
                    class="rounded-lg bg-saffron/10 py-2 font-semibold text-saffron"
                >
                    {{
                        t(':amount added to credit', {
                            amount: money(saved.balance_due),
                        })
                    }}
                </p>
            </div>
            <DialogFooter
                v-if="saved"
                class="grid grid-cols-3 gap-2 sm:grid-cols-3"
            >
                <Button variant="outline" @click="printSaved(saved)"
                    ><Printer class="size-4" />{{ t('Print') }}</Button
                >
                <Button v-if="!saved.offline" variant="outline" as-child
                    ><a
                        :href="
                            whatsappLink(saved.customer_phone, shareText(saved))
                        "
                        target="_blank"
                        rel="noopener"
                        ><MessageCircle class="size-4" />WhatsApp</a
                    ></Button
                >
                <Button data-test="next-bill" @click="newBill">{{
                    t('Next bill')
                }}</Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>

    <!-- Customer picker -->
    <Dialog v-model:open="customerOpen">
        <DialogContent class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle>{{ t('Customer') }}</DialogTitle>
                <DialogDescription>{{
                    t(
                        'Search by name, code or mobile. Needed for credit bills.',
                    )
                }}</DialogDescription>
            </DialogHeader>
            <Input
                v-model="customerQuery"
                type="search"
                autofocus
                :placeholder="t('Name, code or mobile')"
                data-test="customer-search"
            />
            <ul class="max-h-72 divide-y overflow-y-auto">
                <li v-for="c in customerResults" :key="c.id">
                    <button
                        type="button"
                        class="flex w-full items-center justify-between gap-3 px-1 py-2 text-left text-sm hover:bg-muted/40"
                        @click="chooseCustomer(c)"
                    >
                        <span>
                            <span class="block font-semibold">{{
                                c.name
                            }}</span>
                            <span class="text-xs text-muted-foreground"
                                >{{ c.code }} · {{ c.phone ?? '—' }}</span
                            >
                        </span>
                        <span
                            v-if="Number(c.due_amount) > 0"
                            class="text-xs font-semibold text-saffron tabular-nums"
                            >{{
                                t('owes :amount', {
                                    amount: money(c.due_amount),
                                })
                            }}</span
                        >
                    </button>
                </li>
                <li
                    v-if="!customerResults.length"
                    class="py-6 text-center text-sm text-muted-foreground"
                >
                    {{
                        t(
                            'No matching customers. Add new ones under Customers.',
                        )
                    }}
                </li>
            </ul>
        </DialogContent>
    </Dialog>

    <!-- Held bills -->
    <Dialog v-model:open="heldOpen">
        <DialogContent class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle>{{ t('Held bills') }}</DialogTitle>
                <DialogDescription>{{
                    t('Kept on this counter until you resume them.')
                }}</DialogDescription>
            </DialogHeader>
            <ul class="divide-y">
                <li
                    v-for="h in held"
                    :key="h.id"
                    class="flex items-center justify-between gap-3 py-2 text-sm"
                >
                    <span>
                        <span class="block font-semibold">{{
                            h.customer?.name ||
                            h.customerName ||
                            t('Walk-in customer')
                        }}</span>
                        <span class="text-xs text-muted-foreground"
                            >{{ t(':count items', { count: h.lines.length }) }}
                            ·
                            {{
                                new Date(h.heldAt).toLocaleTimeString('en-IN', {
                                    hour: 'numeric',
                                    minute: '2-digit',
                                })
                            }}</span
                        >
                    </span>
                    <span class="flex gap-1">
                        <Button size="sm" @click="resume(h)">{{
                            t('Resume')
                        }}</Button>
                        <Button
                            size="icon"
                            variant="ghost"
                            class="size-8"
                            :aria-label="t('Remove')"
                            @click="dropHeld(h)"
                            ><Trash2 class="size-4"
                        /></Button>
                    </span>
                </li>
            </ul>
        </DialogContent>
    </Dialog>
</template>
