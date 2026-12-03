<script setup lang="ts">
import { Head, router, setLayoutProps } from '@inertiajs/vue3';
import { FileSpreadsheet, Printer } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/composables/useTrans';
import { formatDate, formatMoney, formatQuantity } from '@/lib/format';
import { excel, index, print, show } from '@/routes/reports';

type Column = {
    key: string;
    label: string;
    type: 'text' | 'date' | 'money' | 'qty' | 'int' | 'pct';
    total: boolean;
};
type Filters = {
    from: string;
    to: string;
    store: string;
    by_store: boolean;
    category: string | null;
    sizes_together?: boolean;
};

const props = defineProps<{
    report: {
        key: string;
        title: string;
        description: string;
        note: string | null;
        filters: string[];
    };
    columns: Column[];
    rows: Record<string, string | number | null>[];
    totals: Record<string, string>;
    truncated: boolean;
    filters: Filters;
    stores: { id: string; name: string }[];
    categories: { id: string; name: string; parent_id: string | null }[];
}>();

const { t, locale } = useTrans();

watch(
    () => props.report.key,
    () =>
        setLayoutProps({
            breadcrumbs: [
                { title: 'Reports', href: index() },
                { title: props.report.title, href: show(props.report.key) },
            ],
        }),
    { immediate: true },
);

const has = (f: string) => props.report.filters.includes(f);
const from = ref(props.filters.from);
const to = ref(props.filters.to);
const store = ref(props.filters.store);
const byStore = ref(props.filters.by_store);
const category = ref(props.filters.category ?? '');
const sizesTogether = ref(props.filters.sizes_together ?? false);

const query = computed(() => ({
    from: has('dates') ? from.value : undefined,
    to: has('dates') ? to.value : undefined,
    store: store.value === 'current' ? undefined : store.value,
    by_store: store.value === 'all' && byStore.value ? 1 : undefined,
    category: has('category') && category.value ? category.value : undefined,
    sizes_together:
        has('sizes_together') && sizesTogether.value ? 1 : undefined,
}));

watch([from, to, store, byStore, category, sizesTogether], () =>
    router.get(show(props.report.key), query.value, {
        preserveState: true,
        preserveScroll: true,
        replace: true,
    }),
);

// Quick date ranges (local dates).
const iso = (d: Date) => d.toLocaleDateString('en-CA');
function preset(name: string): void {
    const now = new Date();
    const y = now.getFullYear();
    const m = now.getMonth();
    const ranges: Record<string, [Date, Date]> = {
        today: [now, now],
        yesterday: [
            new Date(y, m, now.getDate() - 1),
            new Date(y, m, now.getDate() - 1),
        ],
        week: [new Date(y, m, now.getDate() - 6), now],
        month: [new Date(y, m, 1), now],
        last_month: [new Date(y, m - 1, 1), new Date(y, m, 0)],
        fy: [new Date(m >= 3 ? y : y - 1, 3, 1), now],
    };
    const range = ranges[name];
    if (!range) return;
    from.value = iso(range[0]);
    to.value = iso(range[1]);
}
const presets = [
    ['today', 'Today'],
    ['yesterday', 'Yesterday'],
    ['week', 'Last 7 days'],
    ['month', 'This month'],
    ['last_month', 'Last month'],
    ['fy', 'This financial year'],
] as const;

function cell(column: Column, value: unknown): string {
    if (value === null || value === undefined || value === '') return '';
    switch (column.type) {
        case 'money':
            return formatMoney(value as string, locale.value, false);
        case 'qty':
            return formatQuantity(
                value as string,
                Number(value) % 1 === 0 ? 0 : 3,
            );
        case 'int':
            return formatQuantity(value as string, 0);
        case 'pct':
            return Number(value).toFixed(1);
        case 'date':
            return formatDate(value as string, locale.value);
        default:
            return String(value);
    }
}
const numeric = (c: Column) => c.type !== 'text' && c.type !== 'date';
const negative = (c: Column, v: unknown) =>
    (c.type === 'money' || c.type === 'pct') && Number(v) < 0;

const excelUrl = computed(
    () => excel(props.report.key, { query: query.value }).url,
);
const printUrl = computed(
    () => print(props.report.key, { query: query.value }).url,
);
</script>

<template>
    <Head :title="t(report.title)" />

    <div class="mx-auto flex w-full max-w-7xl flex-col gap-4 p-4 md:p-6">
        <header class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="text-2xl font-extrabold tracking-tight">
                    {{ t(report.title) }}
                </h1>
                <p class="text-sm text-muted-foreground">
                    {{ t(report.description) }}
                </p>
            </div>
            <div class="flex gap-2">
                <Button variant="outline" as-child data-test="report-excel">
                    <a :href="excelUrl"
                        ><FileSpreadsheet class="size-4" />{{ t('Excel') }}</a
                    >
                </Button>
                <Button variant="outline" as-child data-test="report-print">
                    <a :href="printUrl" target="_blank" rel="noopener"
                        ><Printer class="size-4" />{{ t('Print / PDF') }}</a
                    >
                </Button>
            </div>
        </header>

        <div
            class="flex flex-col gap-3 rounded-xl border bg-card p-3 shadow-xs"
        >
            <div v-if="has('dates')" class="flex flex-wrap items-center gap-2">
                <Input
                    v-model="from"
                    type="date"
                    class="w-40"
                    :aria-label="t('From')"
                    data-test="report-from"
                />
                <span class="text-sm text-muted-foreground">{{ t('to') }}</span>
                <Input
                    v-model="to"
                    type="date"
                    class="w-40"
                    :aria-label="t('To')"
                    data-test="report-to"
                />
                <div class="flex flex-wrap gap-1">
                    <button
                        v-for="[key, label] in presets"
                        :key="key"
                        type="button"
                        class="rounded-full border px-2.5 py-1 text-xs hover:border-primary/40 hover:text-primary"
                        @click="preset(key)"
                    >
                        {{ t(label) }}
                    </button>
                </div>
            </div>
            <div
                v-if="stores.length || has('category')"
                class="flex flex-wrap items-center gap-3"
            >
                <select
                    v-if="stores.length"
                    v-model="store"
                    class="h-9 rounded-md border border-input bg-card px-3 text-sm"
                    :aria-label="t('Store')"
                    data-test="report-store"
                >
                    <option value="current">{{ t('This store') }}</option>
                    <option value="all">{{ t('All stores together') }}</option>
                    <option v-for="s in stores" :key="s.id" :value="s.id">
                        {{ s.name }}
                    </option>
                </select>
                <label
                    v-if="store === 'all' && has('by_store')"
                    class="flex items-center gap-2 text-sm"
                >
                    <input
                        v-model="byStore"
                        type="checkbox"
                        class="size-4 accent-primary"
                        data-test="report-by-store"
                    />
                    {{ t('Show each store separately') }}
                </label>
                <label
                    v-if="has('sizes_together')"
                    class="flex items-center gap-2 text-sm"
                >
                    <input
                        v-model="sizesTogether"
                        type="checkbox"
                        class="size-4 accent-primary"
                        data-test="report-sizes-together"
                    />
                    {{ t('Add up the sizes of each product') }}
                </label>
                <select
                    v-if="has('category')"
                    v-model="category"
                    class="h-9 rounded-md border border-input bg-card px-3 text-sm"
                    :aria-label="t('Category')"
                >
                    <option value="">{{ t('All categories') }}</option>
                    <option v-for="c in categories" :key="c.id" :value="c.id">
                        {{ c.parent_id ? '— ' : '' }}{{ c.name }}
                    </option>
                </select>
            </div>
        </div>

        <div class="overflow-x-auto rounded-xl border bg-card shadow-xs">
            <table class="w-full text-sm" data-test="report-table">
                <thead
                    class="sticky top-0 bg-muted/60 text-left text-xs tracking-wide text-muted-foreground uppercase"
                >
                    <tr>
                        <th
                            v-for="c in columns"
                            :key="c.key"
                            class="px-3 py-3 whitespace-nowrap"
                            :class="numeric(c) ? 'text-right' : ''"
                        >
                            {{ t(c.label) }}
                        </th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <tr
                        v-for="(row, i) in rows"
                        :key="i"
                        class="hover:bg-muted/30"
                    >
                        <td
                            v-for="c in columns"
                            :key="c.key"
                            class="px-3 py-2"
                            :class="[
                                numeric(c)
                                    ? 'text-right whitespace-nowrap tabular-nums'
                                    : '',
                                negative(c, row[c.key])
                                    ? 'text-destructive'
                                    : '',
                            ]"
                        >
                            {{ cell(c, row[c.key]) }}
                        </td>
                    </tr>
                    <tr v-if="!rows.length">
                        <td
                            :colspan="columns.length"
                            class="px-4 py-12 text-center text-muted-foreground"
                        >
                            {{ t('Nothing to show for these filters.') }}
                        </td>
                    </tr>
                </tbody>
                <tfoot
                    v-if="rows.length && Object.keys(totals).length"
                    class="border-t-2 border-foreground/20 bg-muted/40 font-bold"
                >
                    <tr>
                        <td
                            v-for="(c, i) in columns"
                            :key="c.key"
                            class="px-3 py-2.5"
                            :class="
                                numeric(c)
                                    ? 'text-right whitespace-nowrap tabular-nums'
                                    : ''
                            "
                        >
                            <template v-if="totals[c.key] !== undefined">{{
                                cell(c, totals[c.key])
                            }}</template>
                            <template v-else-if="i === 0">{{
                                t('Total')
                            }}</template>
                        </td>
                    </tr>
                </tfoot>
            </table>
        </div>

        <p v-if="report.note" class="text-sm text-muted-foreground">
            {{ t(report.note) }}
        </p>
        <p v-if="truncated" class="text-sm font-semibold text-destructive">
            {{
                t(
                    'Only the first 5,000 rows are shown. Narrow the dates to see the rest.',
                )
            }}
        </p>
    </div>
</template>
