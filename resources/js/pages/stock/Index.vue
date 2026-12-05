<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { History, PackageOpen, Search, Truck } from '@lucide/vue';
import { ref, watch } from 'vue';
import Pagination from '@/components/Pagination.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/composables/useTrans';
import { formatDate, formatMoney, formatQuantity } from '@/lib/format';
import { create as newPurchase } from '@/routes/purchases';
import { index, movements, opening } from '@/routes/stock';

type Row = {
    id: string;
    code: string;
    name: string;
    name_ta: string | null;
    category: string | null;
    unit: string | null;
    decimals: number;
    qty: string;
    /** "10 strip + 3 pcs" for an item with a pack (decision #111). */
    pack_label?: string | null;
    avg_cost: string;
    min_stock: string;
    last_moved_at: string | null;
};

const props = defineProps<{
    rows: {
        data: Row[];
        total: number;
        last_page: number;
        links: { url: string | null; label: string; active: boolean }[];
    };
    filters: {
        search: string;
        category: string | null;
        level: 'all' | 'low' | 'out' | 'in';
    };
    categories: { id: string; name: string }[];
    summary: { stockValue: number; outCount: number; lowCount: number };
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Stock balance', href: index() }] },
});

const { t, locale } = useTrans();
const search = ref(props.filters.search);
const category = ref(props.filters.category ?? '');
const level = ref(props.filters.level);

let timer: ReturnType<typeof setTimeout> | undefined;
watch(search, () => {
    clearTimeout(timer);
    timer = setTimeout(reload, 300);
});
watch([category, level], reload);

function reload(): void {
    router.get(
        index(),
        {
            search: search.value || undefined,
            category: category.value || undefined,
            level: level.value === 'all' ? undefined : level.value,
        },
        { preserveState: true, preserveScroll: true, replace: true },
    );
}

function state(row: Row): { label: string; class: string } {
    const qty = Number(row.qty);
    if (qty <= 0)
        return {
            label: 'Out of stock',
            class: 'bg-destructive/10 text-destructive',
        };
    if (Number(row.min_stock) > 0 && qty <= Number(row.min_stock))
        return { label: 'Low', class: 'bg-saffron/15 text-saffron' };
    return { label: 'In stock', class: 'bg-primary/10 text-primary' };
}

const name = (r: Row) =>
    locale.value === 'ta' && r.name_ta ? r.name_ta : r.name;
</script>

<template>
    <Head :title="t('Stock balance')" />

    <div class="mx-auto flex w-full max-w-7xl flex-col gap-5 p-4 md:p-6">
        <header class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="text-2xl font-extrabold tracking-tight">
                    {{ t('Stock balance') }}
                </h1>
                <p class="text-sm text-muted-foreground">
                    {{
                        t(
                            'What this store has on hand right now, valued at average cost.',
                        )
                    }}
                </p>
            </div>
            <div class="flex flex-wrap gap-2">
                <Button variant="outline" as-child
                    ><Link :href="opening()"
                        ><PackageOpen class="size-4" />{{
                            t('Opening stock')
                        }}</Link
                    ></Button
                >
                <Button variant="outline" as-child
                    ><Link :href="movements()"
                        ><History class="size-4" />{{ t('Movements') }}</Link
                    ></Button
                >
                <Button as-child
                    ><Link :href="newPurchase()"
                        ><Truck class="size-4" />{{ t('New purchase') }}</Link
                    ></Button
                >
            </div>
        </header>

        <div class="grid gap-3 sm:grid-cols-3">
            <div class="rounded-xl border bg-card p-4 shadow-xs">
                <p
                    class="text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                >
                    {{ t('Stock value') }}
                </p>
                <p
                    class="text-2xl font-extrabold tabular-nums"
                    data-test="stock-value"
                >
                    {{ formatMoney(summary.stockValue, locale) }}
                </p>
            </div>
            <button
                type="button"
                class="rounded-xl border bg-card p-4 text-left shadow-xs hover:bg-muted/40"
                :class="level === 'low' ? 'ring-2 ring-saffron' : ''"
                @click="level = level === 'low' ? 'all' : 'low'"
            >
                <p
                    class="text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                >
                    {{ t('Running low') }}
                </p>
                <p class="text-2xl font-extrabold text-saffron tabular-nums">
                    {{ summary.lowCount }}
                </p>
            </button>
            <button
                type="button"
                class="rounded-xl border bg-card p-4 text-left shadow-xs hover:bg-muted/40"
                :class="level === 'out' ? 'ring-2 ring-destructive' : ''"
                @click="level = level === 'out' ? 'all' : 'out'"
            >
                <p
                    class="text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                >
                    {{ t('Out of stock') }}
                </p>
                <p
                    class="text-2xl font-extrabold text-destructive tabular-nums"
                >
                    {{ summary.outCount }}
                </p>
            </button>
        </div>

        <div class="flex flex-wrap items-center gap-3">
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
            <select
                v-model="category"
                class="h-9 rounded-md border border-input bg-card px-3 text-sm"
                :aria-label="t('Category')"
            >
                <option value="">{{ t('All categories') }}</option>
                <option v-for="c in categories" :key="c.id" :value="c.id">
                    {{ c.name }}
                </option>
            </select>
            <select
                v-model="level"
                class="h-9 rounded-md border border-input bg-card px-3 text-sm"
                :aria-label="t('Stock level')"
            >
                <option value="all">{{ t('All items') }}</option>
                <option value="in">{{ t('In stock') }}</option>
                <option value="low">{{ t('Running low') }}</option>
                <option value="out">{{ t('Out of stock') }}</option>
            </select>
        </div>

        <div class="overflow-x-auto rounded-xl border bg-card shadow-xs">
            <table class="w-full min-w-[760px] text-sm">
                <thead
                    class="bg-muted/60 text-left text-xs tracking-wide text-muted-foreground uppercase"
                >
                    <tr>
                        <th class="px-4 py-3">{{ t('Product') }}</th>
                        <th class="px-4 py-3">{{ t('Category') }}</th>
                        <th class="px-4 py-3 text-right">{{ t('On hand') }}</th>
                        <th class="px-4 py-3 text-right">{{ t('Min.') }}</th>
                        <th class="px-4 py-3 text-right">
                            {{ t('Avg cost') }}
                        </th>
                        <th class="px-4 py-3 text-right">{{ t('Value') }}</th>
                        <th class="px-4 py-3">{{ t('Last change') }}</th>
                        <th class="px-4 py-3">{{ t('Status') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <tr
                        v-for="r in rows.data"
                        :key="r.id"
                        class="cursor-pointer hover:bg-muted/30"
                        @click="
                            router.visit(
                                movements({ query: { product: r.id } }),
                            )
                        "
                    >
                        <td class="px-4 py-2.5">
                            <p class="font-semibold">{{ name(r) }}</p>
                            <p class="text-xs text-muted-foreground">
                                {{ r.code }}
                            </p>
                        </td>
                        <td class="px-4 py-2.5 text-muted-foreground">
                            {{ r.category ?? '—' }}
                        </td>
                        <td
                            class="px-4 py-2.5 text-right font-semibold tabular-nums"
                        >
                            {{ formatQuantity(r.qty, r.decimals) }}
                            <span class="font-normal text-muted-foreground">{{
                                r.unit
                            }}</span>
                            <span
                                v-if="r.pack_label"
                                class="block text-xs font-normal text-muted-foreground"
                                >{{ r.pack_label }}</span
                            >
                        </td>
                        <td
                            class="px-4 py-2.5 text-right text-muted-foreground tabular-nums"
                        >
                            {{
                                Number(r.min_stock) > 0
                                    ? formatQuantity(r.min_stock, r.decimals)
                                    : '—'
                            }}
                        </td>
                        <td class="px-4 py-2.5 text-right tabular-nums">
                            {{
                                Number(r.avg_cost)
                                    ? formatMoney(r.avg_cost, locale)
                                    : '—'
                            }}
                        </td>
                        <td
                            class="px-4 py-2.5 text-right font-semibold tabular-nums"
                        >
                            {{
                                formatMoney(
                                    Math.max(Number(r.qty), 0) *
                                        Number(r.avg_cost),
                                    locale,
                                )
                            }}
                        </td>
                        <td
                            class="px-4 py-2.5 whitespace-nowrap text-muted-foreground"
                        >
                            {{ formatDate(r.last_moved_at, locale) }}
                        </td>
                        <td class="px-4 py-2.5">
                            <span
                                class="rounded-full px-2 py-0.5 text-xs font-semibold whitespace-nowrap"
                                :class="state(r).class"
                                >{{ t(state(r).label) }}</span
                            >
                        </td>
                    </tr>
                    <tr v-if="rows.data.length === 0">
                        <td
                            colspan="8"
                            class="px-4 py-12 text-center text-muted-foreground"
                        >
                            <template
                                v-if="search || category || level !== 'all'"
                                >{{
                                    t('No matches. Try another word.')
                                }}</template
                            >
                            <template v-else>
                                {{ t('No stock-tracked products yet.') }}
                            </template>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <Pagination :links="rows.links" :last-page="rows.last_page" />
    </div>
</template>
