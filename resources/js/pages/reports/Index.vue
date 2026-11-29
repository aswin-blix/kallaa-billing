<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import {
    Boxes,
    ChartColumn,
    ChevronRight,
    History,
    Moon,
    Receipt,
    ShoppingCart,
    Truck,
    Wallet,
    Landmark,
} from '@lucide/vue';
import type { LucideIcon } from '@lucide/vue';
import { computed } from 'vue';
import { useTrans } from '@/composables/useTrans';
import { index as dayClosingIndex } from '@/routes/day-closing';
import { index as expensesIndex } from '@/routes/expenses';
import { index as reorderIndex } from '@/routes/reorder';
import { index, show } from '@/routes/reports';
import { index as stockIndex, movements } from '@/routes/stock';

type ReportCard = {
    key: string;
    title: string;
    description: string;
    group: string;
};

const props = defineProps<{ reports: ReportCard[] }>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Reports', href: index() }] },
});

const { t } = useTrans();

const groupIcons: Record<string, LucideIcon> = {
    Sales: Receipt,
    GST: Landmark,
    Purchases: Truck,
    Accounts: Wallet,
    Stock: Boxes,
};
const order = ['Sales', 'GST', 'Purchases', 'Accounts', 'Stock'];

const groups = computed(() =>
    order
        .map((name) => ({
            name,
            icon: groupIcons[name] ?? ChartColumn,
            reports: props.reports.filter((r) => r.group === name),
        }))
        .filter((g) => g.reports.length > 0),
);

const shortcuts = [
    { title: 'Stock balance', href: stockIndex(), icon: Boxes },
    { title: 'Stock movements', href: movements(), icon: History },
    { title: 'Reorder', href: reorderIndex(), icon: ShoppingCart },
    { title: 'Expenses', href: expensesIndex(), icon: Wallet },
    { title: 'Day closing', href: dayClosingIndex(), icon: Moon },
];
</script>

<template>
    <Head :title="t('Reports')" />

    <div class="mx-auto flex w-full max-w-6xl flex-col gap-6 p-4 md:p-6">
        <header>
            <h1
                class="flex items-center gap-2 text-2xl font-extrabold tracking-tight"
            >
                <ChartColumn class="size-6 text-primary" />{{ t('Reports') }}
            </h1>
            <p class="text-sm text-muted-foreground">
                {{
                    t(
                        'Pick a report, choose the dates, then download it as Excel or print / save it as PDF.',
                    )
                }}
            </p>
        </header>

        <section v-for="g in groups" :key="g.name" class="flex flex-col gap-3">
            <h2
                class="flex items-center gap-2 text-sm font-bold tracking-wide text-muted-foreground uppercase"
            >
                <component :is="g.icon" class="size-4" />{{ t(g.name) }}
            </h2>
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                <Link
                    v-for="r in g.reports"
                    :key="r.key"
                    :href="show(r.key)"
                    class="group flex items-start justify-between gap-3 rounded-xl border bg-card p-4 shadow-xs transition hover:border-primary/40 hover:shadow-sm"
                    :data-test="`report-${r.key}`"
                >
                    <div>
                        <p class="font-bold">{{ t(r.title) }}</p>
                        <p class="mt-1 text-sm text-muted-foreground">
                            {{ t(r.description) }}
                        </p>
                    </div>
                    <ChevronRight
                        class="mt-0.5 size-4 shrink-0 text-muted-foreground transition group-hover:translate-x-0.5 group-hover:text-primary"
                    />
                </Link>
            </div>
        </section>

        <section class="flex flex-col gap-3">
            <h2
                class="text-sm font-bold tracking-wide text-muted-foreground uppercase"
            >
                {{ t('Also useful') }}
            </h2>
            <div class="flex flex-wrap gap-2">
                <Link
                    v-for="s in shortcuts"
                    :key="s.title"
                    :href="s.href"
                    class="inline-flex items-center gap-2 rounded-full border bg-card px-3 py-1.5 text-sm hover:border-primary/40"
                    ><component :is="s.icon" class="size-4 text-primary" />{{
                        t(s.title)
                    }}</Link
                >
            </div>
        </section>
    </div>
</template>
