<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Plus, Search } from '@lucide/vue';
import { ref, watch } from 'vue';
import Pagination from '@/components/Pagination.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/composables/useTrans';
import { formatDate, formatDateTime, formatMoney } from '@/lib/format';
import { create as newBill } from '@/routes/billing';
import { index, show } from '@/routes/sales';

type Row = {
    id: string;
    number: string;
    status: 'completed' | 'cancelled';
    sold_at: string;
    customer: string | null;
    phone: string | null;
    items: number;
    grand_total: string;
    balance_due: string;
    counter: string;
    office: boolean;
    due_date: string | null;
};

const props = defineProps<{
    sales: {
        data: Row[];
        last_page: number;
        links: { url: string | null; label: string; active: boolean }[];
    };
    filters: {
        search: string;
        status: string;
        from: string | null;
        to: string | null;
        due: boolean;
    };
    summary: { todayTotal: string; todayCount: number; due: string };
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Bills', href: index() }] },
});

const { t, locale } = useTrans();
const search = ref(props.filters.search);
const status = ref(props.filters.status);
const from = ref(props.filters.from ?? '');
const to = ref(props.filters.to ?? '');
const due = ref(props.filters.due);

let timer: ReturnType<typeof setTimeout> | undefined;
watch(search, () => {
    clearTimeout(timer);
    timer = setTimeout(reload, 300);
});
watch([status, from, to, due], reload);

function reload(): void {
    router.get(
        index(),
        {
            search: search.value || undefined,
            status: status.value,
            from: from.value || undefined,
            to: to.value || undefined,
            due: due.value ? 1 : undefined,
        },
        { preserveState: true, preserveScroll: true, replace: true },
    );
}

const today = new Date().toLocaleDateString('en-CA');
function onlyToday(): void {
    from.value = today;
    to.value = today;
}
</script>

<template>
    <Head :title="t('Bills')" />

    <div class="mx-auto flex w-full max-w-7xl flex-col gap-5 p-4 md:p-6">
        <header class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="text-2xl font-extrabold tracking-tight">
                    {{ t('Bills') }}
                </h1>
                <p class="text-sm text-muted-foreground">
                    {{ t("Every bill made at this store's counters.") }}
                </p>
            </div>
            <Button as-child
                ><Link :href="newBill()"
                    ><Plus class="size-4" />{{ t('New bill') }}</Link
                ></Button
            >
        </header>

        <div class="grid gap-3 sm:grid-cols-2">
            <button
                type="button"
                class="rounded-xl border bg-card p-4 text-left shadow-xs hover:bg-muted/40"
                @click="onlyToday"
            >
                <p
                    class="text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                >
                    {{ t('Sold today') }}
                </p>
                <p class="text-2xl font-extrabold tabular-nums">
                    {{ formatMoney(summary.todayTotal, locale) }}
                    <span class="text-sm font-semibold text-muted-foreground">
                        ·
                        {{
                            t(
                                summary.todayCount === 1
                                    ? '1 bill'
                                    : ':count bills',
                                {
                                    count: summary.todayCount,
                                },
                            )
                        }}</span
                    >
                </p>
            </button>
            <button
                type="button"
                class="rounded-xl border bg-card p-4 text-left shadow-xs hover:bg-muted/40"
                @click="due = !due"
            >
                <p
                    class="text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                >
                    {{ t('Customers owe (credit bills)') }}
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
                    :placeholder="t('Bill no., customer name or mobile')"
                />
            </div>
            <Input
                v-model="from"
                type="date"
                class="w-40"
                :aria-label="t('From')"
            />
            <Input
                v-model="to"
                type="date"
                class="w-40"
                :aria-label="t('To')"
            />
            <select
                v-model="status"
                class="h-9 rounded-md border border-input bg-card px-3 text-sm"
                :aria-label="t('Status')"
            >
                <option value="all">{{ t('All') }}</option>
                <option value="completed">{{ t('Completed') }}</option>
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
            <table class="w-full min-w-[720px] text-sm">
                <thead
                    class="bg-muted/60 text-left text-xs tracking-wide text-muted-foreground uppercase"
                >
                    <tr>
                        <th class="px-4 py-3 font-semibold">{{ t('Time') }}</th>
                        <th class="px-4 py-3 font-semibold">
                            {{ t('Bill no.') }}
                        </th>
                        <th class="px-4 py-3 font-semibold">
                            {{ t('Customer') }}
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
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <tr
                        v-for="s in sales.data"
                        :key="s.id"
                        class="cursor-pointer hover:bg-muted/30"
                        :class="
                            s.status === 'cancelled'
                                ? 'text-muted-foreground'
                                : ''
                        "
                        @click="router.visit(show(s.id))"
                    >
                        <td class="px-4 py-2.5 whitespace-nowrap">
                            {{ formatDateTime(s.sold_at, locale) }}
                        </td>
                        <td class="px-4 py-2.5 font-mono text-xs">
                            <span
                                :class="
                                    s.status === 'cancelled'
                                        ? 'line-through'
                                        : ''
                                "
                                >{{ s.number }}</span
                            >
                            <span
                                v-if="s.status === 'cancelled'"
                                class="ml-2 rounded-full bg-destructive/10 px-2 py-0.5 font-sans text-xs font-semibold text-destructive"
                                >{{ t('Cancelled') }}</span
                            >
                            <span
                                v-else-if="s.office"
                                class="ml-2 rounded-full bg-muted px-2 py-0.5 font-sans text-xs font-semibold text-muted-foreground"
                                >{{ t('Office') }}</span
                            >
                        </td>
                        <td class="px-4 py-2.5">
                            {{ s.customer ?? t('Walk-in') }}
                            <span
                                v-if="s.phone"
                                class="block text-xs text-muted-foreground"
                                >{{ s.phone }}</span
                            >
                        </td>
                        <td class="px-4 py-2.5 text-right tabular-nums">
                            {{ s.items }}
                        </td>
                        <td
                            class="px-4 py-2.5 text-right font-semibold tabular-nums"
                        >
                            {{ formatMoney(s.grand_total, locale) }}
                        </td>
                        <td
                            class="px-4 py-2.5 text-right tabular-nums"
                            :class="
                                Number(s.balance_due) > 0
                                    ? 'font-semibold text-saffron'
                                    : 'text-muted-foreground'
                            "
                        >
                            {{
                                Number(s.balance_due) > 0
                                    ? formatMoney(s.balance_due, locale)
                                    : '—'
                            }}
                            <span
                                v-if="Number(s.balance_due) > 0 && s.due_date"
                                class="block text-xs font-normal"
                                :class="
                                    s.due_date < today
                                        ? 'text-destructive'
                                        : 'text-muted-foreground'
                                "
                                >{{
                                    t('by :date', {
                                        date: formatDate(s.due_date, locale),
                                    })
                                }}</span
                            >
                        </td>
                    </tr>
                    <tr v-if="sales.data.length === 0">
                        <td
                            colspan="6"
                            class="px-4 py-12 text-center text-muted-foreground"
                        >
                            {{ t('No bills found.') }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <Pagination :links="sales.links" :last-page="sales.last_page" />
    </div>
</template>
