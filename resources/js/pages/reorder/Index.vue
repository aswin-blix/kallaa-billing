<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { ShoppingCart } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/composables/useTrans';
import { formatDate, formatQuantity } from '@/lib/format';
import { drafts, index } from '@/routes/reorder';

type Row = {
    id: string;
    code: string;
    name: string;
    unit: string | null;
    decimals: number;
    stock: string;
    min_stock: string;
    daily_sales: string;
    suggested: string;
    supplier_id: string | null;
    supplier: string | null;
    last_date: string | null;
    last_rate: string | null;
};

type Line = {
    picked: boolean;
    qty: string;
    supplier_id: string;
    rate: string;
};

const props = defineProps<{
    rows: Row[];
    cover: number;
    coverOptions: number[];
    category: string | null;
    categories: { id: string; name: string; parent_id: string | null }[];
    suppliers: { id: string; name: string }[];
    limit: number;
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Reorder', href: index() }] },
});

const { t, locale } = useTrans();

const cover = ref(props.cover);
const category = ref(props.category ?? '');
watch([cover, category], () =>
    router.get(
        index(),
        { cover: cover.value, category: category.value || undefined },
        { preserveState: true, preserveScroll: true, replace: true },
    ),
);

const lines = ref<Record<string, Line>>({});
watch(
    () => props.rows,
    (rows) => {
        const next: Record<string, Line> = {};
        for (const r of rows) {
            next[r.id] = {
                picked: lines.value[r.id]?.picked ?? false,
                qty: r.suggested,
                supplier_id:
                    lines.value[r.id]?.supplier_id ?? r.supplier_id ?? '',
                rate: lines.value[r.id]?.rate ?? r.last_rate ?? '',
            };
        }
        lines.value = next;
    },
    { immediate: true },
);

const picked = computed(() =>
    props.rows.filter((r) => lines.value[r.id]?.picked),
);
const allPicked = computed(
    () => props.rows.length > 0 && picked.value.length === props.rows.length,
);
function toggleAll(): void {
    const value = !allPicked.value;
    for (const r of props.rows) {
        const line = lines.value[r.id];
        if (line) line.picked = value;
    }
}
const supplierCount = computed(
    () =>
        new Set(
            picked.value
                .map((r) => lines.value[r.id]?.supplier_id)
                .filter(Boolean),
        ).size,
);
const missingSupplier = computed(() =>
    picked.value.some((r) => !lines.value[r.id]?.supplier_id),
);

const form = useForm({});
const errors = computed(() => form.errors as Record<string, string>);
function create(): void {
    form.transform(() => ({
        lines: picked.value.map((r) => {
            const l = lines.value[r.id] as Line;
            return {
                product_id: r.id,
                supplier_id: l.supplier_id,
                qty: l.qty,
                rate: l.rate === '' ? null : l.rate,
            };
        }),
    })).post(drafts().url, { preserveScroll: true });
}
</script>

<template>
    <Head :title="t('Reorder')" />

    <div class="mx-auto flex w-full max-w-7xl flex-col gap-5 p-4 pb-28 md:p-6">
        <header>
            <h1
                class="flex items-center gap-2 text-2xl font-extrabold tracking-tight"
            >
                <ShoppingCart class="size-6 text-primary" />{{ t('Reorder') }}
            </h1>
            <p class="text-sm text-muted-foreground">
                {{
                    t(
                        'Products at or below their minimum stock in this store. Tick what to buy and Kallaa makes a draft purchase for each supplier.',
                    )
                }}
            </p>
        </header>

        <div class="flex flex-wrap items-center gap-3">
            <label class="flex items-center gap-2 text-sm"
                >{{ t('Buy enough for') }}
                <select
                    v-model.number="cover"
                    class="h-9 rounded-md border border-input bg-card px-3 text-sm"
                >
                    <option v-for="d in coverOptions" :key="d" :value="d">
                        {{ t(':count days', { count: d }) }}
                    </option>
                </select>
            </label>
            <select
                v-model="category"
                class="h-9 rounded-md border border-input bg-card px-3 text-sm"
                :aria-label="t('Category')"
            >
                <option value="">{{ t('All categories') }}</option>
                <option v-for="c in categories" :key="c.id" :value="c.id">
                    {{ c.parent_id ? '— ' : '' }}{{ c.name }}
                </option>
            </select>
            <span class="text-xs text-muted-foreground">{{
                t(
                    'Suggested = sales of the last 30 days for that many days, and at least twice the minimum, minus stock.',
                )
            }}</span>
        </div>
        <p v-if="rows.length >= limit" class="text-sm text-muted-foreground">
            {{
                t('Showing the first :limit products. Pick a category.', {
                    limit,
                })
            }}
        </p>
        <InputError :message="errors.lines" />

        <div class="overflow-x-auto rounded-xl border bg-card shadow-xs">
            <table class="w-full min-w-[980px] text-sm">
                <thead
                    class="bg-muted/60 text-left text-xs tracking-wide text-muted-foreground uppercase"
                >
                    <tr>
                        <th class="w-10 px-4 py-3">
                            <input
                                type="checkbox"
                                class="size-4 accent-primary"
                                :checked="allPicked"
                                :aria-label="t('Select all')"
                                @change="toggleAll"
                            />
                        </th>
                        <th class="px-2 py-3">{{ t('Product') }}</th>
                        <th class="px-4 py-3 text-right">
                            {{ t('Stock / min') }}
                        </th>
                        <th class="px-4 py-3 text-right">
                            {{ t('Sells / day') }}
                        </th>
                        <th class="w-32 px-4 py-3 text-right">
                            {{ t('Order qty') }}
                        </th>
                        <th class="w-56 px-4 py-3">{{ t('Supplier') }}</th>
                        <th class="w-32 px-4 py-3 text-right">
                            {{ t('Rate (before tax)') }}
                        </th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <tr
                        v-for="(r, i) in rows"
                        :key="r.id"
                        :class="lines[r.id]?.picked ? 'bg-primary/5' : ''"
                    >
                        <template v-if="lines[r.id]">
                            <td class="px-4 py-2">
                                <input
                                    v-model="lines[r.id]!.picked"
                                    type="checkbox"
                                    class="size-4 accent-primary"
                                    :aria-label="r.name"
                                    data-test="reorder-pick"
                                />
                            </td>
                            <td class="px-2 py-2">
                                <p class="font-semibold">{{ r.name }}</p>
                                <p class="text-xs text-muted-foreground">
                                    {{ r.code }}
                                    <template v-if="r.last_date">
                                        · {{ t('last bought') }}
                                        {{ formatDate(r.last_date, locale) }}
                                    </template>
                                </p>
                                <p
                                    v-if="
                                        errors[
                                            `lines.${picked.indexOf(r)}.qty`
                                        ] ||
                                        errors[
                                            `lines.${picked.indexOf(r)}.supplier_id`
                                        ]
                                    "
                                    class="text-xs text-destructive"
                                >
                                    {{
                                        errors[
                                            `lines.${picked.indexOf(r)}.qty`
                                        ] ??
                                        errors[
                                            `lines.${picked.indexOf(r)}.supplier_id`
                                        ]
                                    }}
                                </p>
                            </td>
                            <td
                                class="px-4 py-2 text-right whitespace-nowrap tabular-nums"
                            >
                                <span
                                    :class="
                                        Number(r.stock) <= 0
                                            ? 'font-semibold text-destructive'
                                            : ''
                                    "
                                    >{{
                                        formatQuantity(r.stock, r.decimals)
                                    }}</span
                                >
                                <span class="text-muted-foreground">
                                    /
                                    {{
                                        formatQuantity(r.min_stock, r.decimals)
                                    }}
                                    {{ r.unit }}</span
                                >
                            </td>
                            <td
                                class="px-4 py-2 text-right text-muted-foreground tabular-nums"
                            >
                                {{ formatQuantity(r.daily_sales, 2) }}
                            </td>
                            <td class="px-4 py-2">
                                <Input
                                    v-model="lines[r.id]!.qty"
                                    inputmode="decimal"
                                    class="text-right tabular-nums"
                                    :aria-label="t('Order qty')"
                                    @input="lines[r.id]!.picked = true"
                                />
                            </td>
                            <td class="px-4 py-2">
                                <select
                                    v-model="lines[r.id]!.supplier_id"
                                    class="h-9 w-full rounded-md border border-input bg-card px-2 text-sm"
                                    :class="
                                        lines[r.id]!.picked &&
                                        !lines[r.id]!.supplier_id
                                            ? 'border-destructive'
                                            : ''
                                    "
                                    :aria-label="t('Supplier')"
                                    :data-test="`reorder-supplier-${i}`"
                                >
                                    <option value="">
                                        {{ t('Pick a supplier') }}
                                    </option>
                                    <option
                                        v-for="s in suppliers"
                                        :key="s.id"
                                        :value="s.id"
                                    >
                                        {{ s.name }}
                                    </option>
                                </select>
                            </td>
                            <td class="px-4 py-2">
                                <Input
                                    v-model="lines[r.id]!.rate"
                                    inputmode="decimal"
                                    class="text-right tabular-nums"
                                    :placeholder="t('Catalogue')"
                                    :aria-label="t('Rate (before tax)')"
                                />
                            </td>
                        </template>
                    </tr>
                    <tr v-if="!rows.length">
                        <td
                            colspan="7"
                            class="px-4 py-12 text-center text-muted-foreground"
                        >
                            {{
                                t(
                                    'Nothing to reorder. Every product is above its minimum stock.',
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
            class="mx-auto flex max-w-7xl flex-wrap items-center justify-end gap-3"
        >
            <span class="mr-auto text-sm text-muted-foreground">
                <template v-if="missingSupplier">{{
                    t('Pick a supplier for every ticked product.')
                }}</template>
                <template v-else>{{
                    t(':count products ticked · :suppliers suppliers', {
                        count: picked.length,
                        suppliers: supplierCount,
                    })
                }}</template>
            </span>
            <Button
                :disabled="form.processing || !picked.length || missingSupplier"
                data-test="create-drafts"
                @click="create"
                >{{ t('Create draft purchases') }}</Button
            >
        </div>
    </div>
</template>
