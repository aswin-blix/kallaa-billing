<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Plus, Search } from '@lucide/vue';
import { ref, watch } from 'vue';
import Pagination from '@/components/Pagination.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/composables/useTrans';
import { formatDate, formatMoney } from '@/lib/format';
import { create, edit, index, show } from '@/routes/purchases';

type Row = {
    id: string;
    number: string | null;
    status: 'draft' | 'posted' | 'cancelled';
    purchase_date: string;
    supplier: string | null;
    supplier_invoice_no: string | null;
    items: number;
    grand_total: string;
    paid_amount: string;
    balance_due: string;
};

const props = defineProps<{
    purchases: {
        data: Row[];
        total: number;
        last_page: number;
        links: { url: string | null; label: string; active: boolean }[];
    };
    filters: {
        search: string;
        status: string;
        supplier: string | null;
        due: boolean;
    };
    suppliers: { id: string; name: string }[];
    summary: { thisMonth: string; due: string };
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Purchases', href: index() }] },
});

const { t, locale } = useTrans();
const search = ref(props.filters.search);
const status = ref(props.filters.status);
const supplier = ref(props.filters.supplier ?? '');
const due = ref(props.filters.due);

let timer: ReturnType<typeof setTimeout> | undefined;
watch(search, () => {
    clearTimeout(timer);
    timer = setTimeout(reload, 300);
});
watch([status, supplier, due], reload);

function reload(): void {
    router.get(
        index(),
        {
            search: search.value || undefined,
            status: status.value,
            supplier: supplier.value || undefined,
            due: due.value ? 1 : undefined,
        },
        { preserveState: true, preserveScroll: true, replace: true },
    );
}

const open = (row: Row) =>
    router.visit(row.status === 'draft' ? edit(row.id) : show(row.id));

const badge: Record<Row['status'], string> = {
    draft: 'bg-muted text-muted-foreground',
    posted: 'bg-primary/10 text-primary',
    cancelled: 'bg-destructive/10 text-destructive line-through',
};
const statusLabel: Record<Row['status'], string> = {
    draft: 'Draft',
    posted: 'Posted',
    cancelled: 'Cancelled',
};
</script>

<template>
    <Head :title="t('Purchases')" />

    <div class="mx-auto flex w-full max-w-7xl flex-col gap-5 p-4 md:p-6">
        <header class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="text-2xl font-extrabold tracking-tight">
                    {{ t('Purchases') }}
                </h1>
                <p class="text-sm text-muted-foreground">
                    {{
                        t(
                            'Supplier bills for this store. Posting a bill adds its stock.',
                        )
                    }}
                </p>
            </div>
            <Button as-child
                ><Link :href="create()" data-test="new-purchase"
                    ><Plus class="size-4" />{{ t('New purchase') }}</Link
                ></Button
            >
        </header>

        <div class="grid gap-3 sm:grid-cols-2">
            <div class="rounded-xl border bg-card p-4 shadow-xs">
                <p
                    class="text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                >
                    {{ t('Bought this month') }}
                </p>
                <p class="text-2xl font-extrabold tabular-nums">
                    {{ formatMoney(summary.thisMonth, locale) }}
                </p>
            </div>
            <button
                type="button"
                class="rounded-xl border bg-card p-4 text-left shadow-xs hover:bg-muted/40"
                @click="due = !due"
            >
                <p
                    class="text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                >
                    {{ t('Still to pay suppliers') }}
                </p>
                <p
                    class="text-2xl font-extrabold tabular-nums"
                    :class="Number(summary.due) > 0 ? 'text-saffron' : ''"
                >
                    {{ formatMoney(summary.due, locale) }}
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
                    :placeholder="t('Purchase no. or supplier bill no.')"
                />
            </div>
            <select
                v-model="supplier"
                class="h-9 rounded-md border border-input bg-card px-3 text-sm"
                :aria-label="t('Supplier')"
            >
                <option value="">{{ t('All suppliers') }}</option>
                <option v-for="s in suppliers" :key="s.id" :value="s.id">
                    {{ s.name }}
                </option>
            </select>
            <select
                v-model="status"
                class="h-9 rounded-md border border-input bg-card px-3 text-sm"
                :aria-label="t('Status')"
            >
                <option value="all">{{ t('All') }}</option>
                <option value="draft">{{ t('Draft') }}</option>
                <option value="posted">{{ t('Posted') }}</option>
                <option value="cancelled">{{ t('Cancelled') }}</option>
            </select>
            <label class="flex items-center gap-2 text-sm"
                ><input
                    v-model="due"
                    type="checkbox"
                    class="accent-primary"
                />{{ t('Unpaid only') }}</label
            >
        </div>

        <div class="overflow-x-auto rounded-xl border bg-card shadow-xs">
            <table class="w-full min-w-[760px] text-sm">
                <thead
                    class="bg-muted/60 text-left text-xs tracking-wide text-muted-foreground uppercase"
                >
                    <tr>
                        <th class="px-4 py-3 font-semibold">{{ t('Date') }}</th>
                        <th class="px-4 py-3 font-semibold">
                            {{ t('Purchase no.') }}
                        </th>
                        <th class="px-4 py-3 font-semibold">
                            {{ t('Supplier') }}
                        </th>
                        <th class="px-4 py-3 text-right font-semibold">
                            {{ t('Items') }}
                        </th>
                        <th class="px-4 py-3 text-right font-semibold">
                            {{ t('Total') }}
                        </th>
                        <th class="px-4 py-3 text-right font-semibold">
                            {{ t('Due') }}
                        </th>
                        <th class="px-4 py-3 font-semibold">
                            {{ t('Status') }}
                        </th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <tr
                        v-for="p in purchases.data"
                        :key="p.id"
                        class="cursor-pointer hover:bg-muted/30"
                        @click="open(p)"
                    >
                        <td class="px-4 py-2.5 whitespace-nowrap">
                            {{ formatDate(p.purchase_date, locale) }}
                        </td>
                        <td class="px-4 py-2.5 font-mono text-xs">
                            {{ p.number ?? '—' }}
                            <span
                                v-if="p.supplier_invoice_no"
                                class="block font-sans text-muted-foreground"
                                >{{ t('Bill') }}
                                {{ p.supplier_invoice_no }}</span
                            >
                        </td>
                        <td class="px-4 py-2.5 font-semibold">
                            {{ p.supplier }}
                        </td>
                        <td class="px-4 py-2.5 text-right tabular-nums">
                            {{ p.items }}
                        </td>
                        <td
                            class="px-4 py-2.5 text-right font-semibold tabular-nums"
                        >
                            {{ formatMoney(p.grand_total, locale) }}
                        </td>
                        <td
                            class="px-4 py-2.5 text-right tabular-nums"
                            :class="
                                Number(p.balance_due) > 0
                                    ? 'font-semibold text-saffron'
                                    : 'text-muted-foreground'
                            "
                        >
                            {{
                                Number(p.balance_due) > 0
                                    ? formatMoney(p.balance_due, locale)
                                    : '—'
                            }}
                        </td>
                        <td class="px-4 py-2.5">
                            <span
                                class="rounded-full px-2 py-0.5 text-xs font-semibold"
                                :class="badge[p.status]"
                                >{{ t(statusLabel[p.status]) }}</span
                            >
                        </td>
                    </tr>
                    <tr v-if="purchases.data.length === 0">
                        <td
                            colspan="7"
                            class="px-4 py-12 text-center text-muted-foreground"
                        >
                            {{ t('No purchases yet.') }}
                            <Link
                                :href="create()"
                                class="font-semibold text-primary underline"
                                >{{ t('Enter your first supplier bill') }}</Link
                            >
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <Pagination :links="purchases.links" :last-page="purchases.last_page" />
    </div>
</template>
