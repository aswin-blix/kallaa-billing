<script setup lang="ts">
import { Head, Link, router, setLayoutProps, useForm } from '@inertiajs/vue3';
import { ArrowLeft, PackagePlus, Save, Trash2, Truck, X } from '@lucide/vue';
import { computed, nextTick, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import ProductPicker from '@/components/ProductPicker.vue';
import type { PickedProduct } from '@/components/ProductPicker.vue';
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
import { useTrans } from '@/composables/useTrans';
import { formatMoney } from '@/lib/format';
import { calculatePurchase } from '@/lib/purchase';
import { index as mastersIndex } from '@/routes/masters';
import {
    destroy as destroyPurchase,
    index,
    store as storePurchase,
    update as updatePurchase,
} from '@/routes/purchases';

type Supplier = {
    id: string;
    code: string;
    name: string;
    state_code: string | null;
    gstin: string | null;
};
type Line = {
    product: PickedProduct | null;
    product_id: string;
    qty: string;
    free_qty: string;
    /** G5c: qty and free are typed in packs (strips) or in stock units. */
    unit: 'pack' | 'base';
    rate: string;
    discount_pct: string;
    gst_rate: string;
    batch_no: string;
    expiry_date: string;
    mrp: string;
    selling_price: string;
};
type DraftPurchase = {
    id: string;
    supplier_id: string;
    supplier_invoice_no: string | null;
    supplier_invoice_date: string | null;
    purchase_date: string;
    prices_include_tax: boolean;
    other_charges: string;
    notes: string | null;
    items: (Omit<Line, 'qty' | 'free_qty' | 'unit'> & {
        qty: string;
        free_qty: string;
        unit?: 'pack' | 'base';
    })[];
};

const props = defineProps<{
    purchase: DraftPurchase | null;
    suppliers: Supplier[];
    paymentMethods: { id: string; name: string }[];
    gstRates: string[];
    store: { state_code: string | null; claims_input_tax: boolean };
    maxLines: number;
}>();

const { t, locale } = useTrans();

watch(
    () => props.purchase?.id,
    () =>
        setLayoutProps({
            breadcrumbs: [
                { title: 'Purchases', href: index() },
                {
                    title: props.purchase ? 'Draft purchase' : 'New purchase',
                    href: index(),
                },
            ],
        }),
    { immediate: true },
);

const today = new Date().toLocaleDateString('en-CA');
const trimNumber = (v: string | null | undefined): string =>
    v === null || v === undefined || v === '' ? '' : String(Number(v));

type PurchaseForm = {
    supplier_id: string;
    supplier_invoice_no: string;
    supplier_invoice_date: string;
    purchase_date: string;
    prices_include_tax: boolean;
    other_charges: string;
    notes: string;
    items: Line[];
    post_now: boolean;
    add_another: boolean;
    paid_now: string;
    payment_method_id: string;
    payment_reference: string;
};

const form = useForm<PurchaseForm>({
    supplier_id: props.purchase?.supplier_id ?? '',
    supplier_invoice_no: props.purchase?.supplier_invoice_no ?? '',
    supplier_invoice_date: props.purchase?.supplier_invoice_date ?? '',
    purchase_date: props.purchase?.purchase_date ?? today,
    prices_include_tax: props.purchase?.prices_include_tax ?? false,
    other_charges: trimNumber(props.purchase?.other_charges) || '',
    notes: props.purchase?.notes ?? '',
    items: (props.purchase?.items ?? []).map((i): Line => ({
        ...i,
        qty: trimNumber(i.qty),
        free_qty: trimNumber(i.free_qty) === '0' ? '' : trimNumber(i.free_qty),
        unit: i.unit ?? 'base',
        rate: trimNumber(i.rate),
        discount_pct:
            trimNumber(i.discount_pct) === '0'
                ? ''
                : trimNumber(i.discount_pct),
        batch_no: i.batch_no ?? '',
        expiry_date: i.expiry_date ?? '',
        mrp: trimNumber(i.mrp),
        selling_price: trimNumber(i.selling_price),
    })),
    post_now: false,
    add_another: false,
    paid_now: '',
    payment_method_id: props.paymentMethods[0]?.id ?? '',
    payment_reference: '',
});

const showMore = ref(
    form.items.some(
        (i) =>
            i.batch_no ||
            i.expiry_date ||
            i.mrp ||
            i.selling_price ||
            i.product?.track_batches,
    ),
);
/** Phase 12E: batch and expiry must be entered for these, so their columns open by themselves. */
const needsBatch = (line: Line): boolean => !!line.product?.track_batches;
const hasBatchLines = computed(() => form.items.some(needsBatch));
watch(hasBatchLines, (on) => {
    if (on) showMore.value = true;
});

const supplier = computed(() =>
    props.suppliers.find((s) => s.id === form.supplier_id),
);
const isInterstate = computed(
    () =>
        !!props.store.state_code &&
        !!supplier.value?.state_code &&
        props.store.state_code !== supplier.value.state_code,
);

/** How many stock units one typed unit of this line is: the pack size when typed in packs. */
const factorOf = (line: Line): string | null =>
    line.unit === 'pack' && line.product?.pack_size
        ? line.product.pack_size
        : null;
const inStockUnits = (typed: string, factor: string | null): string =>
    factor === null || typed.trim() === '' || Number.isNaN(Number(typed))
        ? typed
        : String(Math.round(Number(typed) * Number(factor) * 1000) / 1000);

const calc = computed(() =>
    calculatePurchase(
        // Rate, MRP and selling price are for one of the product's price units (a strip); the
        // calculator takes qty in stock units, so packs are multiplied out here as the server does.
        form.items.map((l) => ({
            ...l,
            qty: inStockUnits(l.qty, factorOf(l)),
            free_qty: inStockUnits(l.free_qty, factorOf(l)),
            rate_per: l.product?.price_per ?? 1,
        })),
        {
            pricesIncludeTax: form.prices_include_tax,
            isInterstate: isInterstate.value,
            otherCharges: form.other_charges,
            claimsInputTax: props.store.claims_input_tax,
        },
    ),
);

async function addProduct(product: PickedProduct): Promise<void> {
    if (form.items.length >= props.maxLines) return;
    form.items.push({
        product,
        product_id: product.id,
        qty: '1',
        free_qty: '',
        // A medicine bought by the strip is typed in strips; one tap switches to tablets.
        unit: product.pack_size ? 'pack' : 'base',
        rate: trimNumber(product.purchase_price),
        discount_pct: '',
        gst_rate: product.gst_rate,
        batch_no: '',
        expiry_date: '',
        mrp: '',
        selling_price: '',
    });
    await nextTick();
    const qty = document.querySelector<HTMLInputElement>(
        `[data-qty="${form.items.length - 1}"]`,
    );
    qty?.focus();
    qty?.select();
}

function removeLine(index: number): void {
    form.items.splice(index, 1);
}

const err = (index: number, field: string): string | undefined =>
    (form.errors as Record<string, string | undefined>)[
        `items.${index}.${field}`
    ];

const confirmingPost = ref(false);
const confirmingDelete = ref(false);

function submit(post: boolean, addAnother = false): void {
    form.post_now = post;
    form.add_another = addAnother;
    form.transform((data) => ({
        ...data,
        items: data.items.map((line) => {
            const { product: _product, ...rest } = line;
            return rest;
        }),
        paid_now: post ? data.paid_now || 0 : 0,
    }));

    const options = {
        preserveScroll: true,
        onSuccess: () => {
            confirmingPost.value = false;
            // "Enter another" comes back to this same page: start the next bill empty, or the
            // lines just saved would be bought a second time.
            if (addAnother) {
                form.defaults({
                    supplier_id: '',
                    supplier_invoice_no: '',
                    supplier_invoice_date: '',
                    purchase_date: today,
                    prices_include_tax: false,
                    other_charges: '',
                    notes: '',
                    items: [],
                    post_now: false,
                    add_another: false,
                    paid_now: '',
                    payment_reference: '',
                });
                form.reset();
                showMore.value = false;
            }
        },
        onError: () => (confirmingPost.value = false),
    };

    if (props.purchase) {
        form.put(updatePurchase(props.purchase.id).url, options);
    } else {
        form.post(storePurchase().url, options);
    }
}

function openPost(): void {
    form.clearErrors();
    confirmingPost.value = true;
}

function deleteDraft(): void {
    if (!props.purchase) return;
    router.delete(destroyPurchase(props.purchase.id));
}

const money = (v: number | string) => formatMoney(v, locale.value);
</script>

<template>
    <Head :title="purchase ? t('Draft purchase') : t('New purchase')" />

    <div class="mx-auto flex w-full max-w-7xl flex-col gap-5 p-4 pb-28 md:p-6">
        <header class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-3">
                <Button variant="ghost" size="icon" as-child
                    ><Link :href="index()" :aria-label="t('Back')"
                        ><ArrowLeft class="size-4" /></Link
                ></Button>
                <div>
                    <h1 class="text-2xl font-extrabold tracking-tight">
                        {{ purchase ? t('Draft purchase') : t('New purchase') }}
                    </h1>
                    <p class="text-sm text-muted-foreground">
                        {{
                            t(
                                'Enter the supplier bill. Stock is added when you post it.',
                            )
                        }}
                    </p>
                </div>
            </div>
            <Button
                v-if="purchase"
                variant="ghost"
                class="text-destructive"
                @click="confirmingDelete = true"
                ><Trash2 class="size-4" />{{ t('Delete draft') }}</Button
            >
        </header>

        <InputError
            :message="(form.errors as Record<string, string>).purchase"
        />

        <!-- Bill details -->
        <section
            class="grid gap-4 rounded-xl border bg-card p-4 shadow-xs md:grid-cols-4"
        >
            <div class="grid gap-1.5 md:col-span-2">
                <Label for="supplier">{{ t('Supplier') }}</Label>
                <select
                    id="supplier"
                    v-model="form.supplier_id"
                    class="h-9 rounded-md border border-input bg-card px-3 text-sm"
                    data-test="supplier"
                >
                    <option value="" disabled>
                        {{ t('Choose supplier') }}
                    </option>
                    <option v-for="s in suppliers" :key="s.id" :value="s.id">
                        {{ s.name }} ({{ s.code }})
                    </option>
                </select>
                <InputError :message="form.errors.supplier_id" />
                <p
                    v-if="suppliers.length === 0"
                    class="text-xs text-muted-foreground"
                >
                    {{ t('No suppliers yet.') }}
                    <Link
                        :href="mastersIndex('suppliers')"
                        class="font-semibold text-primary underline"
                        >{{ t('Add a supplier') }}</Link
                    >
                </p>
                <p v-else-if="supplier" class="text-xs text-muted-foreground">
                    <template v-if="supplier.gstin"
                        >GSTIN {{ supplier.gstin }} ·
                    </template>
                    <span
                        :class="
                            isInterstate ? 'font-semibold text-saffron' : ''
                        "
                        >{{
                            isInterstate
                                ? t('Other state: IGST')
                                : t('Same state: CGST + SGST')
                        }}</span
                    >
                </p>
            </div>
            <div class="grid gap-1.5">
                <Label for="invoice-no">{{ t('Supplier bill no.') }}</Label>
                <Input
                    id="invoice-no"
                    v-model="form.supplier_invoice_no"
                    maxlength="30"
                />
                <InputError :message="form.errors.supplier_invoice_no" />
            </div>
            <div class="grid gap-1.5">
                <Label for="invoice-date">{{ t('Supplier bill date') }}</Label>
                <Input
                    id="invoice-date"
                    v-model="form.supplier_invoice_date"
                    type="date"
                    :max="today"
                />
                <InputError :message="form.errors.supplier_invoice_date" />
            </div>
            <div class="grid gap-1.5">
                <Label for="purchase-date">{{ t('Stock received on') }}</Label>
                <Input
                    id="purchase-date"
                    v-model="form.purchase_date"
                    type="date"
                    :max="today"
                />
                <InputError :message="form.errors.purchase_date" />
            </div>
            <label
                class="flex items-center gap-2 self-end pb-2 text-sm md:col-span-3"
            >
                <input
                    v-model="form.prices_include_tax"
                    type="checkbox"
                    class="size-4 accent-primary"
                />
                {{ t('Rates on the bill already include GST') }}
            </label>
        </section>

        <!-- Items -->
        <section
            class="flex flex-col gap-3 rounded-xl border bg-card p-4 shadow-xs"
        >
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h2 class="flex items-center gap-2 font-bold">
                    <PackagePlus class="size-4 text-primary" />{{ t('Items') }}
                    <span class="text-sm font-normal text-muted-foreground"
                        >({{ form.items.length }})</span
                    >
                </h2>
                <label class="flex items-center gap-2 text-sm">
                    <input
                        v-model="showMore"
                        type="checkbox"
                        class="accent-primary"
                        :disabled="hasBatchLines"
                    />
                    {{ t('Show batch, expiry and new prices') }}
                </label>
            </div>

            <ProductPicker :autofocus="!purchase" @pick="addProduct" />
            <!-- Said once: on the line's own field when the server names one. -->
            <InputError
                :message="
                    Object.keys(form.errors).some((k) => k.startsWith('items.'))
                        ? undefined
                        : form.errors.items
                "
            />

            <div v-if="form.items.length" class="overflow-x-auto">
                <table
                    class="w-full text-sm"
                    :class="showMore ? 'min-w-[1180px]' : 'min-w-[820px]'"
                >
                    <thead
                        class="text-left text-xs tracking-wide text-muted-foreground uppercase"
                    >
                        <tr class="border-b">
                            <th class="w-8 py-2 pr-2">#</th>
                            <th class="py-2 pr-2">{{ t('Product') }}</th>
                            <th class="w-24 py-2 pr-2 text-right">
                                {{ t('Qty') }}
                            </th>
                            <th class="w-20 py-2 pr-2 text-right">
                                {{ t('Free') }}
                            </th>
                            <th class="w-28 py-2 pr-2 text-right">
                                {{ t('Rate') }}
                            </th>
                            <th class="w-20 py-2 pr-2 text-right">
                                {{ t('Disc %') }}
                            </th>
                            <th class="w-24 py-2 pr-2">GST</th>
                            <template v-if="showMore">
                                <th class="w-28 py-2 pr-2">{{ t('Batch') }}</th>
                                <th class="w-36 py-2 pr-2">
                                    {{ t('Expiry') }}
                                </th>
                                <th class="w-24 py-2 pr-2 text-right">MRP</th>
                                <th class="w-24 py-2 pr-2 text-right">
                                    {{ t('New sell price') }}
                                </th>
                            </template>
                            <th class="w-28 py-2 pr-2 text-right">
                                {{ t('Amount') }}
                            </th>
                            <th class="w-8 py-2"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr
                            v-for="(line, i) in form.items"
                            :key="i"
                            class="align-top"
                        >
                            <td class="py-2 pt-4 pr-2 text-muted-foreground">
                                {{ i + 1 }}
                            </td>
                            <td class="py-2 pt-3 pr-2">
                                <p class="font-semibold">
                                    {{ line.product?.name }}
                                </p>
                                <p class="text-xs text-muted-foreground">
                                    {{ line.product?.code }} ·
                                    {{ line.product?.unit }}
                                    <template v-if="calc.lines[i]">
                                        · {{ t('Cost') }}
                                        {{ money(calc.lines[i].unitCost) }}/{{
                                            line.product?.unit
                                        }}
                                    </template>
                                </p>
                                <InputError :message="err(i, 'product_id')" />
                            </td>
                            <td class="py-2 pr-2">
                                <Input
                                    v-model="line.qty"
                                    :data-qty="i"
                                    inputmode="decimal"
                                    class="text-right tabular-nums"
                                    :aria-label="t('Qty')"
                                />
                                <div
                                    v-if="line.product?.pack_size"
                                    class="mt-1 flex justify-end gap-1 text-xs"
                                    role="group"
                                    :aria-label="t('Count in')"
                                >
                                    <button
                                        v-for="u in ['pack', 'base'] as const"
                                        :key="u"
                                        type="button"
                                        class="rounded-full border px-2 py-0.5"
                                        :class="
                                            line.unit === u
                                                ? 'border-primary bg-primary text-primary-foreground'
                                                : 'text-muted-foreground'
                                        "
                                        :aria-pressed="line.unit === u"
                                        :data-unit="`${i}-${u}`"
                                        @click="line.unit = u"
                                    >
                                        {{
                                            u === 'pack'
                                                ? line.product.pack_unit
                                                : line.product.unit
                                        }}
                                    </button>
                                </div>
                                <p
                                    v-if="factorOf(line) && line.qty"
                                    class="mt-1 text-right text-xs text-muted-foreground tabular-nums"
                                >
                                    =
                                    {{ inStockUnits(line.qty, factorOf(line)) }}
                                    <template v-if="line.free_qty">
                                        +
                                        {{
                                            inStockUnits(
                                                line.free_qty,
                                                factorOf(line),
                                            )
                                        }}
                                    </template>
                                    {{ line.product?.unit }}
                                </p>
                                <InputError :message="err(i, 'qty')" />
                            </td>
                            <td class="py-2 pr-2">
                                <Input
                                    v-model="line.free_qty"
                                    inputmode="decimal"
                                    class="text-right tabular-nums"
                                    placeholder="0"
                                    :aria-label="t('Free')"
                                />
                                <InputError :message="err(i, 'free_qty')" />
                            </td>
                            <td class="py-2 pr-2">
                                <Input
                                    v-model="line.rate"
                                    inputmode="decimal"
                                    class="text-right tabular-nums"
                                    :aria-label="t('Rate')"
                                />
                                <p
                                    v-if="line.product?.price_unit"
                                    class="mt-0.5 text-right text-xs text-muted-foreground"
                                >
                                    {{
                                        t('per :unit', {
                                            unit: line.product.price_unit,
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
                                    :aria-label="t('Disc %')"
                                />
                                <InputError :message="err(i, 'discount_pct')" />
                            </td>
                            <td class="py-2 pr-2">
                                <select
                                    v-model="line.gst_rate"
                                    class="h-9 w-full rounded-md border border-input bg-card px-2 text-sm"
                                    :aria-label="t('GST rate')"
                                >
                                    <option
                                        v-for="r in gstRates"
                                        :key="r"
                                        :value="r"
                                    >
                                        {{ r }}%
                                    </option>
                                </select>
                            </td>
                            <template v-if="showMore">
                                <td class="py-2 pr-2">
                                    <Input
                                        v-model="line.batch_no"
                                        maxlength="30"
                                        class="uppercase placeholder:normal-case"
                                        :required="needsBatch(line)"
                                        :placeholder="
                                            needsBatch(line)
                                                ? t('Required')
                                                : ''
                                        "
                                        :aria-invalid="
                                            needsBatch(line) &&
                                            !!err(i, 'batch_no')
                                        "
                                        :aria-label="t('Batch')"
                                    />
                                    <InputError :message="err(i, 'batch_no')" />
                                </td>
                                <td class="py-2 pr-2">
                                    <Input
                                        v-model="line.expiry_date"
                                        type="date"
                                        :required="needsBatch(line)"
                                        :aria-invalid="
                                            needsBatch(line) &&
                                            !!err(i, 'expiry_date')
                                        "
                                        :aria-label="t('Expiry')"
                                    />
                                    <InputError
                                        :message="err(i, 'expiry_date')"
                                    />
                                </td>
                                <td class="py-2 pr-2">
                                    <Input
                                        v-model="line.mrp"
                                        inputmode="decimal"
                                        class="text-right tabular-nums"
                                        :placeholder="
                                            trimNumber(line.product?.mrp)
                                        "
                                        aria-label="MRP"
                                    />
                                </td>
                                <td class="py-2 pr-2">
                                    <Input
                                        v-model="line.selling_price"
                                        inputmode="decimal"
                                        class="text-right tabular-nums"
                                        :placeholder="
                                            trimNumber(
                                                line.product?.selling_price,
                                            )
                                        "
                                        :aria-label="t('New sell price')"
                                    />
                                </td>
                            </template>
                            <td
                                class="py-2 pt-4 pr-2 text-right font-semibold tabular-nums"
                            >
                                {{ money(calc.lines[i]?.total ?? 0) }}
                                <span
                                    v-if="calc.lines[i]?.tax"
                                    class="block text-[11px] font-normal text-muted-foreground"
                                    >{{ t('incl. GST') }}
                                    {{ money(calc.lines[i].tax) }}</span
                                >
                            </td>
                            <td class="py-2 pt-3">
                                <Button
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
                {{ t('Search above to add the items on this bill.') }}
            </p>
        </section>

        <!-- Totals -->
        <section class="grid gap-4 md:grid-cols-2">
            <div
                class="grid content-start gap-4 rounded-xl border bg-card p-4 shadow-xs"
            >
                <div class="grid gap-1.5">
                    <Label for="other-charges">{{
                        t('Freight / other charges')
                    }}</Label>
                    <Input
                        id="other-charges"
                        v-model="form.other_charges"
                        inputmode="decimal"
                        placeholder="0"
                        class="max-w-40 text-right tabular-nums"
                    />
                    <p class="text-xs text-muted-foreground">
                        {{
                            t(
                                'Added to the item costs in proportion to their value.',
                            )
                        }}
                    </p>
                    <InputError :message="form.errors.other_charges" />
                </div>
                <div class="grid gap-1.5">
                    <Label for="notes">{{ t('Notes') }}</Label>
                    <textarea
                        id="notes"
                        v-model="form.notes"
                        rows="2"
                        maxlength="500"
                        class="rounded-md border border-input bg-card px-3 py-2 text-sm"
                    />
                </div>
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
                <div v-if="calc.totals.discount" class="flex justify-between">
                    <dt class="text-muted-foreground">{{ t('Discount') }}</dt>
                    <dd class="tabular-nums">
                        − {{ money(calc.totals.discount) }}
                    </dd>
                </div>
                <div class="flex justify-between">
                    <dt class="text-muted-foreground">
                        {{ t('Taxable value') }}
                    </dt>
                    <dd class="tabular-nums">
                        {{ money(calc.totals.taxable) }}
                    </dd>
                </div>
                <template v-if="isInterstate">
                    <div class="flex justify-between">
                        <dt class="text-muted-foreground">IGST</dt>
                        <dd class="tabular-nums">
                            {{ money(calc.totals.igst) }}
                        </dd>
                    </div>
                </template>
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
                <div v-if="calc.totals.other" class="flex justify-between">
                    <dt class="text-muted-foreground">
                        {{ t('Other charges') }}
                    </dt>
                    <dd class="tabular-nums">{{ money(calc.totals.other) }}</dd>
                </div>
                <div v-if="calc.totals.roundOff" class="flex justify-between">
                    <dt class="text-muted-foreground">{{ t('Round off') }}</dt>
                    <dd class="tabular-nums">
                        {{ money(calc.totals.roundOff) }}
                    </dd>
                </div>
                <div
                    class="mt-1 flex items-baseline justify-between border-t pt-3"
                >
                    <dt class="font-bold">{{ t('Bill total') }}</dt>
                    <dd
                        class="text-2xl font-extrabold tabular-nums"
                        data-test="grand-total"
                    >
                        {{ money(calc.totals.grandTotal) }}
                    </dd>
                </div>
                <p
                    v-if="!store.claims_input_tax"
                    class="text-xs text-muted-foreground"
                >
                    {{
                        t(
                            'This store has no GSTIN, so GST is counted in the item cost.',
                        )
                    }}
                </p>
            </dl>
        </section>
    </div>

    <!-- Sticky actions -->
    <div
        class="sticky bottom-16 z-20 border-t bg-background/95 px-4 py-3 backdrop-blur md:bottom-0 md:px-6"
    >
        <div
            class="mx-auto flex max-w-7xl flex-wrap items-center justify-end gap-2"
        >
            <span class="mr-auto text-sm text-muted-foreground">
                {{ t('Total') }}
                <strong class="text-foreground tabular-nums">{{
                    money(calc.totals.grandTotal)
                }}</strong>
            </span>
            <Button
                variant="outline"
                :disabled="form.processing"
                @click="submit(false)"
                ><Save class="size-4" />{{ t('Save draft') }}</Button
            >
            <Button
                :disabled="form.processing || form.items.length === 0"
                data-test="post-purchase"
                @click="openPost"
                ><Truck class="size-4" />{{ t('Save & add stock') }}</Button
            >
        </div>
    </div>

    <Dialog v-model:open="confirmingPost">
        <DialogContent class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle>{{ t('Add this stock?') }}</DialogTitle>
                <DialogDescription>
                    {{
                        t(
                            ':count items, bill total :total. After this the purchase can only be cancelled, not edited.',
                            {
                                count: form.items.length,
                                total: money(calc.totals.grandTotal),
                            },
                        )
                    }}
                </DialogDescription>
            </DialogHeader>
            <div class="grid gap-3">
                <div class="grid gap-1.5">
                    <Label for="paid-now">{{
                        t('Paid to supplier now (optional)')
                    }}</Label>
                    <div class="flex gap-2">
                        <Input
                            id="paid-now"
                            v-model="form.paid_now"
                            inputmode="decimal"
                            placeholder="0"
                            class="text-right tabular-nums"
                        />
                        <Button
                            type="button"
                            variant="outline"
                            @click="
                                form.paid_now = String(calc.totals.grandTotal)
                            "
                            >{{ t('Full') }}</Button
                        >
                    </div>
                    <InputError
                        :message="
                            form.errors.paid_now ??
                            (form.errors as Record<string, string>).amount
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
                <InputError
                    :message="
                        Object.keys(form.errors).length
                            ? t('Please fix the highlighted fields.')
                            : undefined
                    "
                />
            </div>
            <DialogFooter class="gap-2">
                <Button
                    variant="outline"
                    :disabled="form.processing"
                    @click="submit(true, true)"
                    >{{ t('Save & enter another') }}</Button
                >
                <Button
                    :disabled="form.processing"
                    data-test="confirm-post"
                    @click="submit(true)"
                    >{{ t('Save & add stock') }}</Button
                >
            </DialogFooter>
        </DialogContent>
    </Dialog>

    <Dialog v-model:open="confirmingDelete">
        <DialogContent class="sm:max-w-sm">
            <DialogHeader>
                <DialogTitle>{{ t('Delete this draft?') }}</DialogTitle>
                <DialogDescription>{{
                    t('No stock has been added from it yet.')
                }}</DialogDescription>
            </DialogHeader>
            <DialogFooter class="gap-2">
                <Button variant="outline" @click="confirmingDelete = false">{{
                    t('Keep')
                }}</Button>
                <Button variant="destructive" @click="deleteDraft">{{
                    t('Delete draft')
                }}</Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
