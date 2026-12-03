<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { PackageOpen, Search } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTrans } from '@/composables/useTrans';
import { formatMoney } from '@/lib/format';
import { index as stockIndex, opening } from '@/routes/stock';
import { store as storeOpening } from '@/routes/stock/opening';

type Row = {
    id: string;
    code: string;
    name: string;
    category: string | null;
    unit: string | null;
    decimals: number;
    purchase_price: string;
    mrp: string | null;
    track_batches: boolean;
};
/** One quantity on the shelf: a product, or one batch of it (Phase 12E). */
type Entry = {
    key: number;
    product_id: string;
    qty: string;
    unit_cost: string;
    batch_no: string;
    expiry_date: string;
    mrp: string;
};

const props = defineProps<{
    rows: Row[];
    total: number;
    limit: number;
    search: string;
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Stock balance', href: stockIndex() },
            { title: 'Opening stock', href: opening() },
        ],
    },
});

const { t, locale } = useTrans();
const search = ref(props.search);
let timer: ReturnType<typeof setTimeout> | undefined;
watch(search, () => {
    clearTimeout(timer);
    timer = setTimeout(
        () =>
            router.get(
                opening(),
                { search: search.value || undefined },
                { preserveState: true, replace: true },
            ),
        300,
    );
});

let nextKey = 0;
const blank = (r: Row): Entry => ({
    key: nextKey++,
    product_id: r.id,
    qty: '',
    unit_cost: String(Number(r.purchase_price)),
    batch_no: '',
    expiry_date: '',
    mrp: r.mrp === null ? '' : String(Number(r.mrp)),
});

const form = useForm({
    as_of: new Date().toLocaleDateString('en-CA'),
    rows: props.rows.map(blank),
});

// A new search keeps what was typed for products still listed.
watch(
    () => props.rows,
    (rows) => {
        form.rows = rows.flatMap((r) => {
            const typed = form.rows.filter((e) => e.product_id === r.id);
            return typed.length ? typed : [blank(r)];
        });
    },
);

const entriesOf = (r: Row) => form.rows.filter((e) => e.product_id === r.id);

/** A batch product can have stock of several batches on the shelf. */
function anotherBatch(r: Row): void {
    const last = entriesOf(r).at(-1);
    const entry = blank(r);
    if (last) entry.unit_cost = last.unit_cost;
    form.rows.splice(form.rows.indexOf(last ?? entry) + 1, 0, entry);
}

function removeEntry(e: Entry): void {
    form.rows.splice(form.rows.indexOf(e), 1);
}

const filled = computed(() => form.rows.filter((r) => Number(r.qty) > 0));
const value = computed(() =>
    filled.value.reduce(
        (sum, r) => sum + Number(r.qty) * Number(r.unit_cost || 0),
        0,
    ),
);
const products = computed(
    () => new Set(filled.value.map((e) => e.product_id)).size,
);

/** The server checks only the filled entries; its errors name them by position. */
function entryError(e: Entry): string | undefined {
    const sent = filled.value.indexOf(e);
    if (sent < 0) return undefined;
    return Object.entries(form.errors as Record<string, string>).find(([key]) =>
        key.startsWith(`rows.${sent}.`),
    )?.[1];
}

function save(): void {
    form.transform((data) => ({
        ...data,
        rows: data.rows
            .filter((r) => Number(r.qty) > 0)
            .map(({ key: _key, ...r }) => ({
                ...r,
                batch_no: r.batch_no || null,
                expiry_date: r.expiry_date || null,
                mrp: r.mrp === '' ? null : r.mrp,
            })),
    })).post(storeOpening().url, {
        preserveScroll: true,
    });
}
</script>

<template>
    <Head :title="t('Opening stock')" />

    <div class="mx-auto flex w-full max-w-5xl flex-col gap-5 p-4 pb-28 md:p-6">
        <header>
            <h1
                class="flex items-center gap-2 text-2xl font-extrabold tracking-tight"
            >
                <PackageOpen class="size-6 text-primary" />{{
                    t('Opening stock')
                }}
            </h1>
            <p class="text-sm text-muted-foreground">
                {{
                    t(
                        'Count what is on the shelf when you start using Kallaa. Only products with no stock entries yet are listed.',
                    )
                }}
            </p>
        </header>

        <div class="flex flex-wrap items-end gap-3">
            <div class="relative min-w-60 flex-1">
                <Search
                    class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                />
                <Input
                    v-model="search"
                    type="search"
                    class="pl-9"
                    :placeholder="t('Name, Tamil name, code or barcode')"
                />
            </div>
            <div class="grid gap-1.5">
                <Label for="as-of">{{ t('Counted on') }}</Label>
                <Input
                    id="as-of"
                    v-model="form.as_of"
                    type="date"
                    class="w-44"
                />
            </div>
        </div>
        <InputError :message="form.errors.rows ?? form.errors.as_of" />
        <p v-if="total > limit" class="text-sm text-muted-foreground">
            {{
                t(
                    'Showing the first :limit of :total products. Search to find others.',
                    { limit, total },
                )
            }}
        </p>

        <div class="overflow-x-auto rounded-xl border bg-card shadow-xs">
            <table class="w-full min-w-[640px] text-sm">
                <thead
                    class="bg-muted/60 text-left text-xs tracking-wide text-muted-foreground uppercase"
                >
                    <tr>
                        <th class="px-4 py-3">{{ t('Product') }}</th>
                        <th class="w-36 px-4 py-3 text-right">
                            {{ t('Quantity') }}
                        </th>
                        <th class="w-36 px-4 py-3 text-right">
                            {{ t('Cost / unit') }}
                        </th>
                        <th class="w-32 px-4 py-3 text-right">
                            {{ t('Value') }}
                        </th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <template v-for="r in rows" :key="r.id">
                        <tr
                            v-for="(e, n) in entriesOf(r)"
                            :key="e.key"
                            :class="n > 0 ? 'border-t-0' : ''"
                        >
                            <td class="px-4 py-2 align-top">
                                <template v-if="n === 0">
                                    <p class="font-semibold">{{ r.name }}</p>
                                    <p class="text-xs text-muted-foreground">
                                        {{ r.code
                                        }}<template v-if="r.category">
                                            · {{ r.category }}</template
                                        >
                                    </p>
                                </template>
                                <div
                                    v-if="r.track_batches"
                                    class="mt-1.5 grid grid-cols-[1fr_9rem_5.5rem] gap-1.5"
                                    data-test="opening-batch"
                                >
                                    <Input
                                        v-model="e.batch_no"
                                        maxlength="30"
                                        class="h-8 uppercase placeholder:normal-case"
                                        :placeholder="t('Batch')"
                                        :aria-label="t('Batch')"
                                    />
                                    <Input
                                        v-model="e.expiry_date"
                                        type="date"
                                        class="h-8"
                                        :required="!!e.batch_no"
                                        :aria-label="t('Expiry')"
                                    />
                                    <Input
                                        v-model="e.mrp"
                                        inputmode="decimal"
                                        class="h-8 text-right tabular-nums"
                                        placeholder="MRP"
                                        aria-label="MRP"
                                    />
                                </div>
                                <p
                                    v-if="entryError(e)"
                                    class="mt-1 text-xs text-destructive"
                                >
                                    {{ entryError(e) }}
                                </p>
                                <div
                                    v-if="r.track_batches"
                                    class="mt-1 flex gap-3 text-xs"
                                >
                                    <button
                                        v-if="n === entriesOf(r).length - 1"
                                        type="button"
                                        class="font-semibold text-primary hover:underline"
                                        @click="anotherBatch(r)"
                                    >
                                        + {{ t('Another batch') }}
                                    </button>
                                    <button
                                        v-if="n > 0"
                                        type="button"
                                        class="text-muted-foreground hover:underline"
                                        @click="removeEntry(e)"
                                    >
                                        {{ t('Remove') }}
                                    </button>
                                </div>
                            </td>
                            <td class="px-4 py-2 align-top">
                                <div class="flex items-center gap-1.5">
                                    <Input
                                        v-model="e.qty"
                                        inputmode="decimal"
                                        class="text-right tabular-nums"
                                        placeholder="0"
                                        :aria-label="t('Quantity')"
                                    />
                                    <span
                                        class="w-8 text-xs text-muted-foreground"
                                        >{{ r.unit }}</span
                                    >
                                </div>
                            </td>
                            <td class="px-4 py-2 align-top">
                                <Input
                                    v-model="e.unit_cost"
                                    inputmode="decimal"
                                    class="text-right tabular-nums"
                                    :aria-label="t('Cost / unit')"
                                />
                            </td>
                            <td
                                class="px-4 py-2 pt-4 text-right align-top tabular-nums"
                            >
                                {{
                                    Number(e.qty) > 0
                                        ? formatMoney(
                                              Number(e.qty) *
                                                  Number(e.unit_cost || 0),
                                              locale,
                                          )
                                        : '—'
                                }}
                            </td>
                        </tr>
                    </template>
                    <tr v-if="rows.length === 0">
                        <td
                            colspan="4"
                            class="px-4 py-12 text-center text-muted-foreground"
                        >
                            {{
                                search
                                    ? t('No matches. Try another word.')
                                    : t(
                                          'Every product already has stock entries in this store.',
                                      )
                            }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    <div
        class="sticky bottom-16 z-20 border-t bg-background/95 px-4 py-3 backdrop-blur md:bottom-0 md:px-6"
    >
        <div
            class="mx-auto flex max-w-5xl flex-wrap items-center justify-end gap-3"
        >
            <span class="mr-auto text-sm text-muted-foreground">
                {{
                    t(':count products · value :value', {
                        count: products,
                        value: formatMoney(value, locale),
                    })
                }}
            </span>
            <Button
                :disabled="form.processing || filled.length === 0"
                data-test="save-opening"
                @click="save"
                >{{ t('Save opening stock') }}</Button
            >
        </div>
    </div>
</template>
