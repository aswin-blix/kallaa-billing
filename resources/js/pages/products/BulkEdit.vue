<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { RotateCcw, Search, Wand2 } from '@lucide/vue';
import { computed, reactive, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/composables/useTrans';
import { bulkEdit, bulkUpdate, index } from '@/routes/products';

type Row = {
    id: string;
    code: string;
    name: string;
    unit: string | null;
    category: string | null;
    purchase_price: string;
    selling_price: string;
    mrp: string | null;
    gst_rate: string;
    min_stock: string;
    is_highlighted: boolean;
    is_active: boolean;
};
type Editable = Omit<Row, 'code' | 'name' | 'unit' | 'category'> & {
    mrp: string;
};

const props = defineProps<{
    rows: Row[];
    limit: number;
    filters: { search: string; category: string | null; status: string };
    categories: { id: string; name: string }[];
    gstRates: string[];
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Products', href: index() },
            { title: 'Bulk edit', href: bulkEdit() },
        ],
    },
});

const { t } = useTrans();

const fields = [
    'purchase_price',
    'selling_price',
    'mrp',
    'gst_rate',
    'min_stock',
    'is_highlighted',
    'is_active',
] as const;
const toEditable = (r: Row): Editable => ({
    ...r,
    mrp: r.mrp ?? '',
    purchase_price: r.purchase_price,
    selling_price: r.selling_price,
    min_stock: String(Number(r.min_stock)),
});

const original = computed(
    () => new Map(props.rows.map((r) => [r.id, toEditable(r)])),
);
const edits = reactive<Record<string, Editable>>({});
watch(
    () => props.rows,
    (rows) => {
        for (const key of Object.keys(edits)) delete edits[key];
        for (const r of rows) edits[r.id] = toEditable(r);
    },
    { immediate: true },
);

const changedIds = computed(() =>
    props.rows
        .filter((r) =>
            fields.some(
                (f) =>
                    String(edits[r.id]?.[f]) !==
                    String(original.value.get(r.id)?.[f]),
            ),
        )
        .map((r) => r.id),
);
const isChanged = (id: string, field: (typeof fields)[number]) =>
    String(edits[id]?.[field]) !== String(original.value.get(id)?.[field]);

// ---- filters ----
const search = ref(props.filters.search);
const category = ref(props.filters.category ?? '');
function applyFilters(): void {
    if (
        changedIds.value.length &&
        !window.confirm?.(t('You have unsaved changes. Discard them?'))
    )
        return;
    router.get(
        bulkEdit(),
        {
            search: search.value || undefined,
            category: category.value || undefined,
        },
        { preserveScroll: true },
    );
}

// ---- select + adjust ----
const selected = ref<string[]>([]);
const allSelected = computed(
    () => selected.value.length === props.rows.length && props.rows.length > 0,
);
function toggleAll(): void {
    selected.value = allSelected.value ? [] : props.rows.map((r) => r.id);
}

const adjust = reactive({
    field: 'selling_price' as 'selling_price' | 'purchase_price' | 'mrp',
    mode: 'percent' as 'percent' | 'amount',
    value: '',
    round: '1' as '0' | '0.5' | '1',
});

function applyAdjust(): void {
    const amount = Number(adjust.value);
    if (!amount || !selected.value.length) return;

    for (const id of selected.value) {
        const row = edits[id];
        const current = Number(row[adjust.field]);
        if (adjust.field === 'mrp' && row.mrp === '') continue;
        let next =
            adjust.mode === 'percent'
                ? current * (1 + amount / 100)
                : current + amount;
        const step = Number(adjust.round);
        if (step > 0) next = Math.round(next / step) * step;
        row[adjust.field] = Math.max(0, next).toFixed(2);
    }
}

// ---- save ----
const errors = ref<Record<string, string>>({});
const saving = ref(false);

function save(): void {
    const payload = changedIds.value.map((id) => {
        const r = edits[id];
        return {
            id,
            purchase_price: r.purchase_price,
            selling_price: r.selling_price,
            mrp: r.mrp === '' ? null : r.mrp,
            gst_rate: String(Number(r.gst_rate)),
            min_stock: r.min_stock === '' ? 0 : r.min_stock,
            is_highlighted: r.is_highlighted,
            is_active: r.is_active,
        };
    });

    saving.value = true;
    router.put(
        bulkUpdate(),
        { rows: payload },
        {
            preserveScroll: true,
            onError: (e) => (errors.value = e),
            onSuccess: () => (errors.value = {}),
            onFinish: () => (saving.value = false),
        },
    );
}

function rowError(id: string): string | undefined {
    const i = changedIds.value.indexOf(id);
    if (i < 0) return undefined;
    return Object.entries(errors.value).find(([k]) =>
        k.startsWith(`rows.${i}.`),
    )?.[1];
}

function reset(): void {
    for (const r of props.rows) edits[r.id] = toEditable(r);
    errors.value = {};
}

const cellInput =
    'h-8 w-24 rounded-md border border-input bg-transparent px-2 text-right text-sm tabular-nums focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none';
</script>

<template>
    <Head :title="t('Bulk edit')" />

    <div
        class="mx-auto flex w-full max-w-7xl flex-col gap-5 p-4 pb-28 md:p-6 md:pb-28"
    >
        <header>
            <h1 class="text-2xl font-extrabold tracking-tight">
                {{ t('Bulk edit prices') }}
            </h1>
            <p class="text-sm text-muted-foreground">
                {{
                    t(
                        "Change many products at once. Every price change is kept in the product's price history.",
                    )
                }}
            </p>
        </header>

        <div class="flex flex-wrap items-end gap-3">
            <div class="relative min-w-56 flex-1">
                <Search
                    class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                />
                <Input
                    id="bulk-search"
                    v-model="search"
                    type="search"
                    class="pl-9"
                    :placeholder="t('Name, code or barcode')"
                    @keydown.enter.prevent="applyFilters"
                />
            </div>
            <select
                id="bulk-category"
                v-model="category"
                class="h-9 rounded-md border border-input bg-card px-3 text-sm"
                :aria-label="t('Category')"
            >
                <option value="">{{ t('All categories') }}</option>
                <option v-for="c in categories" :key="c.id" :value="c.id">
                    {{ c.name }}
                </option>
            </select>
            <Button variant="outline" @click="applyFilters">{{
                t('Show')
            }}</Button>
        </div>

        <section
            class="flex flex-wrap items-end gap-3 rounded-xl border bg-card p-4 shadow-xs"
        >
            <div class="flex items-center gap-2 font-bold">
                <Wand2 class="size-4 text-saffron" />{{
                    t('Adjust selected (:count)', { count: selected.length })
                }}
            </div>
            <select
                v-model="adjust.field"
                class="h-9 rounded-md border border-input bg-transparent px-2 text-sm"
                :aria-label="t('Field')"
            >
                <option value="selling_price">{{ t('Selling price') }}</option>
                <option value="purchase_price">
                    {{ t('Purchase price') }}
                </option>
                <option value="mrp">MRP</option>
            </select>
            <select
                v-model="adjust.mode"
                class="h-9 rounded-md border border-input bg-transparent px-2 text-sm"
                :aria-label="t('By')"
            >
                <option value="percent">{{ t('by %') }}</option>
                <option value="amount">{{ t('by ₹') }}</option>
            </select>
            <Input
                v-model="adjust.value"
                type="number"
                step="0.01"
                class="w-28"
                :placeholder="
                    adjust.mode === 'percent' ? '+5 / -10' : '+2 / -1'
                "
                :aria-label="t('Amount')"
            />
            <select
                v-model="adjust.round"
                class="h-9 rounded-md border border-input bg-transparent px-2 text-sm"
                :aria-label="t('Round to')"
            >
                <option value="1">{{ t('round to ₹1') }}</option>
                <option value="0.5">{{ t('round to 50 paise') }}</option>
                <option value="0">{{ t("don't round") }}</option>
            </select>
            <Button
                variant="outline"
                :disabled="!selected.length || !adjust.value"
                @click="applyAdjust"
                >{{ t('Apply') }}</Button
            >
        </section>

        <p v-if="rows.length >= limit" class="text-sm text-saffron">
            {{
                t(
                    'Showing the first :limit products. Narrow the search to see others.',
                    { limit },
                )
            }}
        </p>

        <div class="overflow-x-auto rounded-xl border bg-card shadow-xs">
            <table class="w-full min-w-[960px] text-sm">
                <thead
                    class="bg-muted/60 text-left text-xs tracking-wide text-muted-foreground uppercase"
                >
                    <tr>
                        <th class="px-3 py-3">
                            <input
                                type="checkbox"
                                class="accent-primary"
                                :checked="allSelected"
                                :aria-label="t('Select all')"
                                @change="toggleAll"
                            />
                        </th>
                        <th class="px-3 py-3 font-semibold">
                            {{ t('Product') }}
                        </th>
                        <th class="px-3 py-3 text-right font-semibold">
                            {{ t('Buy') }}
                        </th>
                        <th class="px-3 py-3 text-right font-semibold">
                            {{ t('Sell') }}
                        </th>
                        <th class="px-3 py-3 text-right font-semibold">MRP</th>
                        <th class="px-3 py-3 font-semibold">GST</th>
                        <th class="px-3 py-3 text-right font-semibold">
                            {{ t('Min stock') }}
                        </th>
                        <th class="px-3 py-3 font-semibold">{{ t('Tile') }}</th>
                        <th class="px-3 py-3 font-semibold">
                            {{ t('Active') }}
                        </th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <template v-for="r in rows" :key="r.id">
                        <tr
                            :class="
                                changedIds.includes(r.id)
                                    ? 'bg-highlight/30'
                                    : ''
                            "
                        >
                            <td class="px-3 py-2">
                                <input
                                    v-model="selected"
                                    type="checkbox"
                                    class="accent-primary"
                                    :value="r.id"
                                    :aria-label="r.name"
                                />
                            </td>
                            <td class="px-3 py-2">
                                <span class="font-semibold">{{ r.name }}</span>
                                <span
                                    class="block text-xs text-muted-foreground"
                                    >{{ r.code }} · {{ r.unit
                                    }}<template v-if="r.category">
                                        · {{ r.category }}</template
                                    ></span
                                >
                            </td>
                            <td class="px-3 py-2 text-right">
                                <input
                                    v-model="edits[r.id].purchase_price"
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    :class="[
                                        cellInput,
                                        isChanged(r.id, 'purchase_price')
                                            ? 'border-saffron'
                                            : '',
                                    ]"
                                    :aria-label="`${r.name} ${t('Buy')}`"
                                />
                            </td>
                            <td class="px-3 py-2 text-right">
                                <input
                                    v-model="edits[r.id].selling_price"
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    :class="[
                                        cellInput,
                                        isChanged(r.id, 'selling_price')
                                            ? 'border-saffron'
                                            : '',
                                    ]"
                                    :aria-label="`${r.name} ${t('Sell')}`"
                                />
                            </td>
                            <td class="px-3 py-2 text-right">
                                <input
                                    v-model="edits[r.id].mrp"
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    :class="[
                                        cellInput,
                                        isChanged(r.id, 'mrp')
                                            ? 'border-saffron'
                                            : '',
                                    ]"
                                    :aria-label="`${r.name} MRP`"
                                />
                            </td>
                            <td class="px-3 py-2">
                                <select
                                    v-model="edits[r.id].gst_rate"
                                    class="h-8 rounded-md border border-input bg-transparent px-2 text-sm"
                                    :class="
                                        isChanged(r.id, 'gst_rate')
                                            ? 'border-saffron'
                                            : ''
                                    "
                                    :aria-label="`${r.name} GST`"
                                >
                                    <option
                                        v-for="rate in gstRates"
                                        :key="rate"
                                        :value="rate"
                                    >
                                        {{ rate }}%
                                    </option>
                                </select>
                            </td>
                            <td class="px-3 py-2 text-right">
                                <input
                                    v-model="edits[r.id].min_stock"
                                    type="number"
                                    step="0.001"
                                    min="0"
                                    :class="[
                                        cellInput,
                                        'w-20',
                                        isChanged(r.id, 'min_stock')
                                            ? 'border-saffron'
                                            : '',
                                    ]"
                                    :aria-label="`${r.name} ${t('Min stock')}`"
                                />
                            </td>
                            <td class="px-3 py-2 text-center">
                                <input
                                    v-model="edits[r.id].is_highlighted"
                                    type="checkbox"
                                    class="accent-primary"
                                    :aria-label="`${r.name} ${t('Tile')}`"
                                />
                            </td>
                            <td class="px-3 py-2 text-center">
                                <input
                                    v-model="edits[r.id].is_active"
                                    type="checkbox"
                                    class="accent-primary"
                                    :aria-label="`${r.name} ${t('Active')}`"
                                />
                            </td>
                        </tr>
                        <tr v-if="rowError(r.id)">
                            <td
                                colspan="9"
                                class="px-3 pb-2 text-sm text-destructive"
                            >
                                {{ rowError(r.id) }}
                            </td>
                        </tr>
                    </template>
                    <tr v-if="rows.length === 0">
                        <td
                            colspan="9"
                            class="px-4 py-10 text-center text-muted-foreground"
                        >
                            {{ t('No products match.') }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    <div
        v-if="changedIds.length"
        class="fixed inset-x-0 bottom-16 z-20 px-4 md:right-6 md:bottom-4 md:left-auto md:w-auto"
    >
        <div
            class="mx-auto flex max-w-xl items-center justify-between gap-4 rounded-xl border bg-card p-3 shadow-lg"
        >
            <span class="text-sm font-semibold">{{
                t(':count products changed', { count: changedIds.length })
            }}</span>
            <div class="flex gap-2">
                <Button variant="ghost" size="sm" @click="reset"
                    ><RotateCcw class="size-4" />{{ t('Undo') }}</Button
                >
                <Button
                    size="sm"
                    :disabled="saving"
                    data-test="save-bulk"
                    @click="save"
                    >{{ t('Save changes') }}</Button
                >
            </div>
        </div>
    </div>
</template>
