<script setup lang="ts">
import { Head, Link, setLayoutProps, useForm } from '@inertiajs/vue3';
import {
    ArrowLeft,
    PackagePlus,
    Save,
    Search,
    UserRound,
    X,
} from '@lucide/vue';
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import SellItemPicker from '@/components/SellItemPicker.vue';
import type { SellItem } from '@/components/SellItemPicker.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTrans } from '@/composables/useTrans';
import { addDays, documentLabel, documentPlural } from '@/lib/documents';
import type { DocumentKind, FormKind } from '@/lib/documents';
import { formatMoney } from '@/lib/format';
import QtyUnitSwitch from '@/components/QtyUnitSwitch.vue';
import { capBatchRates } from '@/lib/batches';
import { factorOf, inStockUnits } from '@/lib/packs';
import type { QtyUnit } from '@/lib/packs';
import type { Batch } from '@/lib/batches';
import { priceFor, reprice } from '@/lib/priceList';
import type { PriceList } from '@/lib/priceList';
import { calculateSale, uuidv7 } from '@/lib/sale';
import {
    customers as customersRoute,
    priceList as priceListRoute,
} from '@/routes/billing';
import {
    index as documentsIndex,
    show as showDocument,
    store as storeDocument,
    update as updateDocument,
} from '@/routes/documents';
import { store as storeInvoice } from '@/routes/invoices';
import { index as salesIndex } from '@/routes/sales';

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
type Line = {
    item: SellItem;
    qty: string;
    /** Typed in the item's pack (strips) or in stock units (decision #111). */
    unit?: QtyUnit;
    rate: string;
    discount_pct: string;
    /** The rate the line last got by itself (lib/batches.ts). */
    auto?: string;
    /** A bill from a challan: the batches the goods already left from. */
    batches?: Batch[] | null;
};
type Method = { id: string; name: string; kind: string };

const props = defineProps<{
    kind: FormKind;
    document: { id: string; number: string } | null;
    source: { id: string; kind: DocumentKind; number: string } | null;
    filled: {
        customer: Customer | null;
        customer_name: string | null;
        customer_phone: string | null;
        valid_until: string | null;
        bill_discount: string;
        notes: string | null;
        items: {
            item: SellItem;
            batches: Batch[] | null;
            qty: string;
            unit?: QtyUnit;
            rate: string;
            discount_pct: string;
        }[];
    } | null;
    lockedLines: boolean;
    store: { is_tax_invoice: boolean; state_code: string | null };
    paymentMethods: Method[];
    canChangePrice: boolean;
    maxLines: number;
}>();

const { t, locale } = useTrans();
const money = (v: number | string) => formatMoney(v, locale.value);
const trim = (v: string | number | null | undefined): string =>
    v === null || v === undefined || v === '' ? '' : String(Number(v));
const today = new Date().toLocaleDateString('en-CA');
const isInvoice = computed(() => props.kind === 'invoice');

const title = computed(() => {
    if (props.document) {
        return t('Change :document', {
            document: t(documentLabel(props.kind)),
        });
    }
    return isInvoice.value
        ? t('New invoice')
        : t('New :document', {
              document: t(documentLabel(props.kind)).toLowerCase(),
          });
});

watch(
    () => props.kind,
    () =>
        setLayoutProps({
            breadcrumbs: isInvoice.value
                ? [
                      { title: 'Bills', href: salesIndex() },
                      { title: 'New invoice', href: salesIndex() },
                  ]
                : [
                      {
                          title: documentPlural(props.kind as DocumentKind),
                          href: documentsIndex({
                              query: { kind: props.kind },
                          }),
                      },
                      {
                          title: props.document?.number ?? 'New',
                          href: documentsIndex({
                              query: { kind: props.kind },
                          }),
                      },
                  ],
        }),
    { immediate: true },
);

type Form = {
    id: string;
    kind: FormKind;
    from: string;
    customer_id: string;
    customer_name: string;
    customer_phone: string;
    valid_until: string;
    due_date: string;
    bill_discount: string;
    notes: string;
    items: Line[];
    paid_now: string;
    payment_method_id: string;
    payment_reference: string;
};

const form = useForm<Form>({
    id: uuidv7(),
    kind: props.kind,
    from: props.source?.id ?? '',
    customer_id: props.filled?.customer?.id ?? '',
    customer_name: props.filled?.customer
        ? ''
        : (props.filled?.customer_name ?? ''),
    customer_phone: props.filled?.customer_phone ?? '',
    valid_until:
        props.filled?.valid_until ??
        (props.kind === 'quotation' ? addDays(today, 15) : ''),
    due_date: '',
    bill_discount:
        trim(props.filled?.bill_discount) === '0'
            ? ''
            : trim(props.filled?.bill_discount),
    notes: props.filled?.notes ?? '',
    items: (props.filled?.items ?? []).map((l) => ({
        item: l.item,
        batches: l.batches,
        qty: trim(l.qty),
        unit: l.unit ?? 'base',
        rate: trim(l.rate),
        discount_pct: trim(l.discount_pct) === '0' ? '' : trim(l.discount_pct),
    })),
    paid_now: '',
    payment_method_id: props.paymentMethods[0]?.id ?? '',
    payment_reference: '',
});

/* ---------- Customer ---------- */
const customer = ref<Customer | null>(props.filled?.customer ?? null);
const priceList = ref<PriceList | null>(null);
const customerQuery = ref('');
const customerResults = ref<Customer[]>([]);
const customerOpen = ref(false);
const typingName = ref(
    !props.filled?.customer && !!props.filled?.customer_name,
);
let customerTimer: ReturnType<typeof setTimeout> | undefined;

watch(customerQuery, (term) => {
    clearTimeout(customerTimer);
    if (term.trim() === '') {
        customerResults.value = [];
        return;
    }
    customerTimer = setTimeout(async () => {
        try {
            const response = await fetch(
                customersRoute.url({ query: { q: term.trim() } }),
                { headers: { Accept: 'application/json' } },
            );
            customerResults.value = (
                (await response.json()) as { data: Customer[] }
            ).data;
            customerOpen.value = true;
        } catch {
            customerResults.value = [];
        }
    }, 200);
});
onBeforeUnmount(() => clearTimeout(customerTimer));

async function loadPriceList(c: Customer | null): Promise<PriceList | null> {
    if (!c?.price_list_id) return null;
    try {
        const response = await fetch(priceListRoute.url(c.price_list_id), {
            headers: { Accept: 'application/json' },
        });
        if (!response.ok) return null;
        return ((await response.json()) as { data: PriceList | null }).data;
    } catch {
        return null;
    }
}

async function chooseCustomer(c: Customer | null): Promise<void> {
    customer.value = c;
    form.customer_id = c?.id ?? '';
    if (c) {
        form.customer_name = '';
        form.customer_phone = c.phone ?? '';
        typingName.value = false;
    }
    customerQuery.value = '';
    customerOpen.value = false;
    const list = await loadPriceList(c);
    if (customer.value?.id !== c?.id) return; // changed again meanwhile
    // From a challan the rates are already agreed: keep them.
    if (!props.lockedLines) {
        reprice(form.items, priceList.value, list);
    }
    priceList.value = list;
}

// A filled form (edit or "make from") already has its customer's rates; load the list for new lines.
if (customer.value) {
    void loadPriceList(customer.value).then((l) => (priceList.value = l));
}

function onCustomerBlur(): void {
    setTimeout(() => (customerOpen.value = false), 150);
}

/* ---------- Lines ---------- */
/** A line's quantity in stock units: strips are counted in tablets, as the server keeps them. */
const stockQty = (line: Line): string =>
    inStockUnits(line.qty, factorOf(line.unit, line.item.pack_size));

async function addItem(item: SellItem): Promise<void> {
    if (form.items.length >= props.maxLines || props.lockedLines) return;
    const existing = form.items.findIndex((l) => l.item.id === item.id);
    if (existing >= 0) {
        form.items[existing].qty = String(
            Number(form.items[existing].qty || 0) + 1,
        );
        return;
    }
    form.items.push({
        item,
        qty: '1',
        // Strips first for an item with a pack, as at the counter.
        unit: item.pack_size ? 'pack' : 'base',
        rate: trim(priceFor(priceList.value, item.id, item.price)),
        discount_pct: '',
    });
    await nextTick();
    const qty = document.querySelector<HTMLInputElement>(
        `[data-qty="${form.items.length - 1}"]`,
    );
    qty?.focus();
    qty?.select();
}

function removeLine(i: number): void {
    form.items.splice(i, 1);
}

// Never above the MRP of the batches the goods come from (the server checks it too, Phase 12E).
watch(
    () =>
        form.items
            .map((l) => [l.item.id, l.qty, l.unit, l.rate].join('|'))
            .join() + String(priceList.value?.id ?? ''),
    () =>
        capBatchRates(
            form.items,
            (l) => priceFor(priceList.value, l.item.id, l.item.price),
            stockQty,
        ),
    { immediate: true },
);

const isInterstate = computed(
    () =>
        !!props.store.state_code &&
        !!customer.value?.gstin &&
        !!customer.value?.state_code &&
        customer.value.state_code !== props.store.state_code,
);

const calc = computed(() =>
    calculateSale(
        form.items.map((l) => ({
            qty: stockQty(l) || 0,
            rate: l.rate || 0,
            rate_per: l.item.price_per ?? 1,
            discount_pct: l.discount_pct || 0,
            gst_rate: l.item.gst_rate,
            price_includes_tax: l.item.price_includes_tax,
        })),
        {
            billDiscount: form.bill_discount || 0,
            isTaxInvoice: props.store.is_tax_invoice,
            isInterstate: isInterstate.value,
        },
    ),
);

const balance = computed(() =>
    Math.max(0, calc.value.totals.grandTotal - Number(form.paid_now || 0)),
);

const err = (i: number, field: string): string | undefined =>
    (form.errors as Record<string, string | undefined>)[`items.${i}.${field}`];
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);

/* ---------- Save ---------- */
function submit(): void {
    form.transform((data) => {
        const items = data.items.map((l) => ({
            product_id: l.item.id,
            qty: l.qty,
            unit: l.unit ?? 'base',
            rate: l.rate,
            discount_pct: l.discount_pct || 0,
        }));
        const common = {
            customer_id: data.customer_id || null,
            customer_name: data.customer_id ? null : data.customer_name || null,
            customer_phone: data.customer_phone || null,
            bill_discount: data.bill_discount || 0,
            notes: data.notes || null,
            from: data.from || null,
            items,
        };
        if (isInvoice.value) {
            return {
                ...common,
                id: data.id,
                due_date: data.due_date || null,
                payments:
                    Number(data.paid_now) > 0
                        ? [
                              {
                                  payment_method_id: data.payment_method_id,
                                  amount: data.paid_now,
                                  reference: data.payment_reference || null,
                              },
                          ]
                        : [],
            };
        }
        return {
            ...common,
            kind: data.kind,
            valid_until:
                data.kind === 'quotation' ? data.valid_until || null : null,
        };
    });

    const options = { preserveScroll: true };
    if (isInvoice.value) {
        form.post(storeInvoice().url, options);
    } else if (props.document) {
        form.put(updateDocument(props.document.id).url, options);
    } else {
        form.post(storeDocument().url, options);
    }
}

const backHref = computed(() =>
    props.document
        ? showDocument(props.document.id)
        : props.source
          ? showDocument(props.source.id)
          : isInvoice.value
            ? salesIndex()
            : documentsIndex({ query: { kind: props.kind } }),
);

const saveLabel = computed(() => {
    if (isInvoice.value) return t('Save invoice');
    if (props.kind === 'challan') return t('Save & send goods');
    return t('Save');
});
</script>

<template>
    <Head :title="title" />

    <div class="mx-auto flex w-full max-w-6xl flex-col gap-5 p-4 pb-28 md:p-6">
        <header class="flex flex-wrap items-center gap-3">
            <Button variant="ghost" size="icon" as-child
                ><Link :href="backHref" :aria-label="t('Back')"
                    ><ArrowLeft class="size-4" /></Link
            ></Button>
            <div>
                <h1 class="text-2xl font-extrabold tracking-tight">
                    {{ title }}
                    <span
                        v-if="document"
                        class="font-mono text-lg text-muted-foreground"
                        >{{ document.number }}</span
                    >
                </h1>
                <p class="text-sm text-muted-foreground">
                    <template v-if="source">
                        {{
                            t('From :document :number', {
                                document: t(
                                    documentLabel(source.kind),
                                ).toLowerCase(),
                                number: source.number,
                            })
                        }}.
                    </template>
                    <template v-if="kind === 'quotation'">{{
                        t(
                            'A price offer. Nothing changes in stock or accounts.',
                        )
                    }}</template>
                    <template v-else-if="kind === 'order'">{{
                        t(
                            'The customer has agreed. Nothing changes in stock yet.',
                        )
                    }}</template>
                    <template v-else-if="kind === 'challan'">{{
                        t(
                            'Goods leave with this challan: stock goes down now. Make the bill later.',
                        )
                    }}</template>
                    <template v-else-if="lockedLines">{{
                        t(
                            'These goods already left with the challan, so items and quantities stay as they are.',
                        )
                    }}</template>
                    <template v-else>{{
                        t(
                            'A bill made at the desk. It can be paid later, by a due date.',
                        )
                    }}</template>
                </p>
            </div>
        </header>

        <InputError
            :message="
                errors.document ?? errors.from ?? errors.sale ?? errors.id
            "
        />

        <!-- Customer -->
        <section
            class="grid gap-4 rounded-xl border bg-card p-4 shadow-xs md:grid-cols-3"
        >
            <div class="grid content-start gap-1.5 md:col-span-2">
                <Label for="customer-search">{{ t('Customer') }}</Label>
                <div
                    v-if="customer"
                    class="flex items-start justify-between gap-3 rounded-lg border bg-muted/30 px-3 py-2"
                    data-test="chosen-customer"
                >
                    <div class="text-sm">
                        <p class="font-semibold">
                            <UserRound
                                class="mr-1 inline size-4 text-primary"
                            />{{ customer.name }}
                            <span class="font-normal text-muted-foreground"
                                >({{ customer.code }})</span
                            >
                        </p>
                        <p class="text-xs text-muted-foreground">
                            <template v-if="customer.phone"
                                >{{ customer.phone }} · </template
                            ><template v-if="customer.gstin"
                                >GSTIN {{ customer.gstin }} · </template
                            >{{ t('Owes') }} {{ money(customer.due_amount) }}
                        </p>
                        <p
                            v-if="priceList"
                            class="mt-0.5 text-xs font-semibold text-saffron"
                        >
                            {{ t(':list prices', { list: priceList.name }) }}
                        </p>
                    </div>
                    <Button
                        v-if="!lockedLines || !source"
                        variant="ghost"
                        size="sm"
                        @click="chooseCustomer(null)"
                        >{{ t('Change') }}</Button
                    >
                </div>
                <template v-else-if="!typingName">
                    <div class="relative">
                        <Search
                            class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                        />
                        <Input
                            id="customer-search"
                            v-model="customerQuery"
                            type="search"
                            class="pl-9"
                            autocomplete="off"
                            :placeholder="
                                t('Search customer by name, code or phone')
                            "
                            data-test="customer-search"
                            @blur="onCustomerBlur"
                        />
                        <ul
                            v-if="customerOpen && customerQuery"
                            class="absolute z-30 mt-1 max-h-72 w-full overflow-y-auto rounded-lg border bg-popover p-1 shadow-lg"
                        >
                            <li
                                v-for="c in customerResults"
                                :key="c.id"
                                class="cursor-pointer rounded-md px-3 py-2 text-sm hover:bg-accent"
                                @mousedown.prevent="chooseCustomer(c)"
                            >
                                <span class="font-semibold">{{ c.name }}</span>
                                <span class="text-xs text-muted-foreground">
                                    · {{ c.code }}
                                    <template v-if="c.phone"
                                        >· {{ c.phone }}</template
                                    ></span
                                >
                            </li>
                            <li
                                v-if="customerResults.length === 0"
                                class="px-3 py-3 text-center text-sm text-muted-foreground"
                            >
                                {{
                                    t(
                                        'No matching customers. Add new ones under Customers.',
                                    )
                                }}
                            </li>
                        </ul>
                    </div>
                    <button
                        type="button"
                        class="justify-self-start text-xs font-semibold text-primary hover:underline"
                        @click="typingName = true"
                    >
                        {{ t('Not in the list? Type a name instead') }}
                    </button>
                </template>
                <div v-else class="grid gap-2 sm:grid-cols-2">
                    <Input
                        id="customer-search"
                        v-model="form.customer_name"
                        maxlength="120"
                        :placeholder="t('Customer name')"
                        data-test="customer-name"
                    />
                    <Input
                        v-model="form.customer_phone"
                        inputmode="tel"
                        maxlength="15"
                        :placeholder="t('Phone (optional)')"
                    />
                    <button
                        type="button"
                        class="justify-self-start text-xs font-semibold text-primary hover:underline"
                        @click="typingName = false"
                    >
                        {{ t('Choose from customers') }}
                    </button>
                </div>
                <InputError
                    :message="
                        errors.customer_id ??
                        errors.customer_name ??
                        errors.customer_phone
                    "
                />
                <p
                    v-if="customer && store.is_tax_invoice"
                    class="text-xs text-muted-foreground"
                >
                    {{
                        isInterstate
                            ? t('Other state: IGST')
                            : t('Same state: CGST + SGST')
                    }}
                </p>
            </div>

            <div v-if="kind === 'quotation'" class="grid content-start gap-1.5">
                <Label for="valid-until">{{ t('Offer valid until') }}</Label>
                <Input
                    id="valid-until"
                    v-model="form.valid_until"
                    type="date"
                    :min="today"
                />
                <InputError :message="errors.valid_until" />
            </div>
        </section>

        <!-- Items -->
        <section
            class="flex flex-col gap-3 rounded-xl border bg-card p-4 shadow-xs"
        >
            <h2 class="flex items-center gap-2 font-bold">
                <PackagePlus class="size-4 text-primary" />{{ t('Items') }}
                <span class="text-sm font-normal text-muted-foreground"
                    >({{ form.items.length }})</span
                >
            </h2>
            <SellItemPicker
                v-if="!lockedLines"
                :autofocus="!document && !source"
                @pick="addItem"
            />
            <InputError :message="errors.items" />

            <div v-if="form.items.length" class="overflow-x-auto">
                <table class="w-full min-w-[720px] text-sm">
                    <thead
                        class="text-left text-xs tracking-wide text-muted-foreground uppercase"
                    >
                        <tr class="border-b">
                            <th class="w-8 py-2 pr-2">#</th>
                            <th class="py-2 pr-2">{{ t('Item') }}</th>
                            <th class="w-24 py-2 pr-2 text-right">
                                {{ t('Qty') }}
                            </th>
                            <th class="w-28 py-2 pr-2 text-right">
                                {{ t('Rate') }}
                            </th>
                            <th class="w-20 py-2 pr-2 text-right">
                                {{ t('Disc %') }}
                            </th>
                            <th class="w-28 py-2 pr-2 text-right">
                                {{ t('Amount') }}
                            </th>
                            <th class="w-8 py-2"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr
                            v-for="(line, i) in form.items"
                            :key="line.item.id"
                            class="align-top"
                        >
                            <td class="py-2 pt-4 pr-2 text-muted-foreground">
                                {{ i + 1 }}
                            </td>
                            <td class="py-2 pt-3 pr-2">
                                <p class="font-semibold">
                                    {{
                                        locale === 'ta' && line.item.name_ta
                                            ? line.item.name_ta
                                            : line.item.name
                                    }}
                                </p>
                                <p class="text-xs text-muted-foreground">
                                    {{ line.item.code }} · {{ line.item.unit }}
                                    <template v-if="store.is_tax_invoice">
                                        · GST
                                        {{ line.item.gst_rate }}%</template
                                    >
                                </p>
                                <InputError :message="err(i, 'product_id')" />
                            </td>
                            <td class="py-2 pr-2">
                                <Input
                                    v-model="line.qty"
                                    :data-qty="i"
                                    inputmode="decimal"
                                    class="text-right tabular-nums"
                                    :disabled="lockedLines"
                                    :aria-label="t('Qty')"
                                />
                                <QtyUnitSwitch
                                    v-if="line.item.pack_size"
                                    :id="i"
                                    v-model="line.unit"
                                    :pack-unit="line.item.pack_unit"
                                    :unit="line.item.unit"
                                    :disabled="lockedLines"
                                />
                                <InputError :message="err(i, 'qty')" />
                            </td>
                            <td class="py-2 pr-2">
                                <Input
                                    v-model="line.rate"
                                    inputmode="decimal"
                                    class="text-right tabular-nums"
                                    :disabled="!canChangePrice"
                                    :aria-label="t('Rate')"
                                />
                                <p
                                    v-if="line.item.price_unit"
                                    class="mt-0.5 text-right text-xs text-muted-foreground"
                                >
                                    {{
                                        t('per :unit', {
                                            unit: line.item.price_unit,
                                        })
                                    }}
                                </p>
                                <InputError :message="err(i, 'rate')" />
                            </td>
                            <td class="py-2 pr-2">
                                <Input
                                    v-model="line.discount_pct"
                                    inputmode="decimal"
                                    class="text-right tabular-nums"
                                    placeholder="0"
                                    :disabled="!canChangePrice"
                                    :aria-label="t('Disc %')"
                                />
                            </td>
                            <td
                                class="py-2 pt-4 pr-2 text-right font-semibold tabular-nums"
                            >
                                {{ money(calc.lines[i]?.total ?? 0) }}
                            </td>
                            <td class="py-2 pt-3">
                                <Button
                                    v-if="!lockedLines"
                                    variant="ghost"
                                    size="icon"
                                    :aria-label="t('Remove')"
                                    @click="removeLine(i)"
                                    ><X class="size-4"
                                /></Button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p
                v-else
                class="rounded-lg border border-dashed py-10 text-center text-sm text-muted-foreground"
            >
                {{ t('Search above to add items.') }}
            </p>
        </section>

        <!-- Totals, payment -->
        <section class="grid gap-4 md:grid-cols-2">
            <div
                class="grid content-start gap-4 rounded-xl border bg-card p-4 shadow-xs"
            >
                <div v-if="canChangePrice" class="grid gap-1.5">
                    <Label for="bill-discount">{{
                        t('Discount on total (₹)')
                    }}</Label>
                    <Input
                        id="bill-discount"
                        v-model="form.bill_discount"
                        inputmode="decimal"
                        placeholder="0"
                        class="max-w-40 text-right tabular-nums"
                    />
                    <InputError :message="errors.bill_discount" />
                </div>
                <div class="grid gap-1.5">
                    <Label for="notes">{{ t('Notes') }}</Label>
                    <textarea
                        id="notes"
                        v-model="form.notes"
                        rows="2"
                        maxlength="300"
                        class="rounded-md border border-input bg-card px-3 py-2 text-sm"
                        :placeholder="
                            kind === 'quotation'
                                ? t(
                                      'Delivery time, terms, anything the customer should know',
                                  )
                                : ''
                        "
                    />
                </div>

                <template v-if="isInvoice">
                    <div class="grid gap-1.5 border-t pt-4">
                        <Label for="paid-now">{{
                            t('Received now (optional)')
                        }}</Label>
                        <div class="flex gap-2">
                            <Input
                                id="paid-now"
                                v-model="form.paid_now"
                                inputmode="decimal"
                                placeholder="0"
                                class="max-w-40 text-right tabular-nums"
                                data-test="paid-now"
                            />
                            <Button
                                type="button"
                                variant="outline"
                                @click="
                                    form.paid_now = String(
                                        calc.totals.grandTotal,
                                    )
                                "
                                >{{ t('Full') }}</Button
                            >
                        </div>
                        <InputError
                            :message="
                                errors.payments ?? errors['payments.0.amount']
                            "
                        />
                    </div>
                    <div
                        v-if="Number(form.paid_now) > 0"
                        class="grid grid-cols-2 gap-2"
                    >
                        <div class="grid gap-1.5">
                            <Label for="paid-method">{{ t('Paid by') }}</Label>
                            <select
                                id="paid-method"
                                v-model="form.payment_method_id"
                                class="h-9 rounded-md border border-input bg-card px-3 text-sm"
                            >
                                <option
                                    v-for="m in paymentMethods"
                                    :key="m.id"
                                    :value="m.id"
                                >
                                    {{ m.name }}
                                </option>
                            </select>
                        </div>
                        <div class="grid gap-1.5">
                            <Label for="paid-ref">{{ t('Reference') }}</Label>
                            <Input
                                id="paid-ref"
                                v-model="form.payment_reference"
                                maxlength="40"
                            />
                        </div>
                    </div>
                    <div v-if="balance > 0" class="grid gap-1.5">
                        <Label for="due-date">{{ t('To be paid by') }}</Label>
                        <div class="flex flex-wrap items-center gap-2">
                            <Input
                                id="due-date"
                                v-model="form.due_date"
                                type="date"
                                :min="today"
                                class="max-w-44"
                                data-test="due-date"
                            />
                            <Button
                                v-for="days in [7, 15, 30]"
                                :key="days"
                                type="button"
                                variant="outline"
                                size="sm"
                                @click="form.due_date = addDays(today, days)"
                                >{{ t(':days days', { days }) }}</Button
                            >
                        </div>
                        <p class="text-xs text-muted-foreground">
                            {{
                                customer
                                    ? t(":amount goes on :name's account.", {
                                          amount: money(balance),
                                          name: customer.name,
                                      })
                                    : t(
                                          'Choose a customer from the list to leave money unpaid.',
                                      )
                            }}
                        </p>
                        <InputError :message="errors.due_date" />
                    </div>
                </template>
            </div>

            <dl
                class="grid content-start gap-2 rounded-xl border bg-card p-4 text-sm shadow-xs"
            >
                <div class="flex justify-between">
                    <dt class="text-muted-foreground">
                        {{ t('Items value') }}
                    </dt>
                    <dd class="tabular-nums">{{ money(calc.totals.gross) }}</dd>
                </div>
                <div
                    v-if="calc.totals.lineDiscount + calc.totals.billDiscount"
                    class="flex justify-between"
                >
                    <dt class="text-muted-foreground">{{ t('Discount') }}</dt>
                    <dd class="tabular-nums">
                        −
                        {{
                            money(
                                calc.totals.lineDiscount +
                                    calc.totals.billDiscount,
                            )
                        }}
                    </dd>
                </div>
                <template v-if="store.is_tax_invoice">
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
                    <template v-else>
                        <div class="flex justify-between">
                            <dt class="text-muted-foreground">CGST</dt>
                            <dd class="tabular-nums">
                                {{ money(calc.totals.cgst) }}
                            </dd>
                        </div>
                        <div class="flex justify-between">
                            <dt class="text-muted-foreground">SGST</dt>
                            <dd class="tabular-nums">
                                {{ money(calc.totals.sgst) }}
                            </dd>
                        </div>
                    </template>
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
                    <dt class="font-bold">{{ t('Total') }}</dt>
                    <dd
                        class="text-2xl font-extrabold tabular-nums"
                        data-test="grand-total"
                    >
                        {{ money(calc.totals.grandTotal) }}
                    </dd>
                </div>
                <div
                    v-if="isInvoice && Number(form.paid_now) > 0"
                    class="flex justify-between"
                >
                    <dt class="text-muted-foreground">
                        {{ t('Balance due') }}
                    </dt>
                    <dd class="font-semibold text-saffron tabular-nums">
                        {{ money(balance) }}
                    </dd>
                </div>
            </dl>
        </section>
    </div>

    <!-- Sticky save bar: above the phone menu, beside the sidebar. Buttons on the left: pop-up messages
         appear bottom-right and would cover them. -->
    <div
        class="sticky bottom-16 z-20 border-t bg-background/95 px-4 py-3 backdrop-blur md:bottom-0 md:px-6"
    >
        <div class="mx-auto flex max-w-6xl flex-wrap items-center gap-2">
            <Button
                :disabled="form.processing || form.items.length === 0"
                data-test="save-document"
                @click="submit"
                ><Save class="size-4" />{{ saveLabel }}</Button
            >
            <Button variant="outline" as-child
                ><Link :href="backHref">{{ t('Back') }}</Link></Button
            >
            <span class="text-sm text-muted-foreground">
                {{ t('Total') }}
                <strong class="text-foreground tabular-nums">{{
                    money(calc.totals.grandTotal)
                }}</strong>
            </span>
        </div>
    </div>
</template>
