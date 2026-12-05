<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import {
    AlertTriangle,
    ArrowDownRight,
    ArrowLeftRight,
    ArrowUpRight,
    Banknote,
    CalendarClock,
    ChartColumn,
    FileBadge,
    HandCoins,
    KeyRound,
    MonitorSmartphone,
    PackageX,
    ShoppingCart,
    Store,
    Truck,
} from '@lucide/vue';
import type { LucideIcon } from '@lucide/vue';
import { computed, ref } from 'vue';
import BusinessTypePicker from '@/components/BusinessTypePicker.vue';
import SalesTrendChart from '@/components/SalesTrendChart.vue';
import { Button } from '@/components/ui/button';
import { useTrans } from '@/composables/useTrans';
import { kindLabels } from '@/lib/dayClosing';
import { formatMoney, formatQuantity } from '@/lib/format';
import { dashboard } from '@/routes';
import { edit as billSettingsEdit } from '@/routes/bill-settings';
import { create as billingCreate } from '@/routes/billing';
import { index as dayClosingIndex } from '@/routes/day-closing';
import { index as purchasesIndex } from '@/routes/purchases';
import { index as receiptsIndex } from '@/routes/receipts';
import { index as reorderIndex } from '@/routes/reorder';
import { index as reportsIndex } from '@/routes/reports';
import { expiry as stockExpiry, index as stockIndex } from '@/routes/stock';
import { switchMethod } from '@/routes/stores';
import { update as saveBusinessType } from '@/routes/business-type';
import { index as transfersIndex } from '@/routes/transfers';
import type { BusinessTypeOption } from '@/types/tenant';

type Period = { sales: string; bills: number; profit: string; average: string };
type Stats = {
    today: Period;
    yesterday: Period;
    month: Period;
    trend: { date: string; sales: string; bills: number }[];
    topItems: { name: string; qty: string; unit: string; sales: string }[];
    paymentMix: Record<string, string>;
    attention: {
        outOfStock: number;
        lowStock: number;
        expiredBatches: number;
        expiringBatches: number;
        drugLicence: { until: string; expired: boolean } | null;
        customerDue: string;
        supplierDue: string;
        transfersWaiting: number;
        expectedCash: string | null;
        dayClosed: boolean;
    };
    stores: {
        id: string;
        name: string;
        today: string;
        bills: number;
        month: string;
    }[];
};

const props = defineProps<{
    stats: Stats | null;
    storeLoginCode: string | null;
    /** Only for the owner, until "What kind of business is this?" is answered. */
    businessTypeOptions?: BusinessTypeOption[] | null;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Dashboard', href: dashboard() }],
    },
});

const page = usePage();
const { t, locale } = useTrans();
const money = (v: string | number) => formatMoney(v, locale.value);

const user = computed(() => page.props.auth.user);
const permissions = computed(
    () => (page.props.auth.permissions as string[] | undefined) ?? [],
);
const can = (p: string) => permissions.value.includes(p);
const tenant = computed(() => page.props.tenant);
const store = computed(() => tenant.value?.currentStore ?? null);
const licence = computed(() => tenant.value?.licence ?? null);

// ---- one-time question: what kind of business is this? ----
const businessType = ref<string | null>(null);
const savingType = ref(false);
function answerBusinessType(): void {
    if (!businessType.value) return;
    router.put(
        saveBusinessType().url,
        { business_type: businessType.value },
        {
            preserveScroll: true,
            onStart: () => (savingType.value = true),
            onFinish: () => (savingType.value = false),
        },
    );
}

const greeting = computed(() => {
    const hour = new Date().getHours();
    return hour < 12
        ? 'Good morning'
        : hour < 17
          ? 'Good afternoon'
          : 'Good evening';
});

const expiresOn = computed(() =>
    licence.value
        ? new Intl.DateTimeFormat(locale.value === 'ta' ? 'ta-IN' : 'en-IN', {
              day: 'numeric',
              month: 'long',
              year: 'numeric',
          }).format(new Date(licence.value.expiresOn))
        : '',
);
const licenceTone = computed(() => {
    const days = licence.value?.daysLeft ?? -1;
    if (days < 0 || licence.value?.status !== 'active') return 'bad';
    if (days <= 7) return 'warn';
    return 'ok';
});

function localName(s: { name: string; name_ta: string | null }): string {
    return locale.value === 'ta' && s.name_ta ? s.name_ta : s.name;
}

/** Change against yesterday, as a whole percentage (null when yesterday was 0). */
function change(now: string, before: string): number | null {
    const b = Number(before);
    if (b === 0) return null;
    return Math.round(((Number(now) - b) / b) * 100);
}

const kpis = computed(() => {
    const s = props.stats;
    if (!s) return [];
    return [
        {
            label: 'Sales today',
            value: money(s.today.sales),
            sub: t('Yesterday :amount', { amount: money(s.yesterday.sales) }),
            delta: change(s.today.sales, s.yesterday.sales),
        },
        {
            label: 'Bills today',
            value: String(s.today.bills),
            sub: t('Average bill :amount', { amount: money(s.today.average) }),
            delta: change(String(s.today.bills), String(s.yesterday.bills)),
        },
        {
            label: 'Gross profit today',
            value: money(s.today.profit),
            sub: t('Before GST, at cost'),
            delta: change(s.today.profit, s.yesterday.profit),
        },
        {
            label: 'This month',
            value: money(s.month.sales),
            sub: t(':bills bills · profit :profit', {
                bills: s.month.bills,
                profit: money(s.month.profit),
            }),
            delta: null,
        },
    ];
});

const mixTotal = computed(() =>
    Object.values(props.stats?.paymentMix ?? {}).reduce(
        (sum, v) => sum + Number(v),
        0,
    ),
);

type AttentionItem = {
    icon: LucideIcon;
    label: string;
    value: string;
    href:
        | ReturnType<typeof stockIndex>
        | ReturnType<typeof stockExpiry>
        | ReturnType<typeof billSettingsEdit>;
    tone: 'warn' | 'plain';
};
const attention = computed<AttentionItem[]>(() => {
    const a = props.stats?.attention;
    if (!a) return [];
    const items: AttentionItem[] = [];
    if (a.outOfStock + a.lowStock > 0 && can('stock.manage')) {
        items.push({
            icon: PackageX,
            label: 'Out of stock / running low',
            value: `${a.outOfStock} / ${a.lowStock}`,
            href: reorderIndex(),
            tone: a.outOfStock > 0 ? 'warn' : 'plain',
        });
    }
    if (a.expiredBatches + a.expiringBatches > 0 && can('stock.manage')) {
        items.push({
            icon: CalendarClock,
            label: 'Expired / expiring in 30 days',
            value: `${a.expiredBatches} / ${a.expiringBatches}`,
            href: stockExpiry({
                query: { show: a.expiredBatches > 0 ? 'expired' : '30' },
            }),
            tone: a.expiredBatches > 0 ? 'warn' : 'plain',
        });
    }
    if (a.drugLicence && can('settings.store')) {
        items.push({
            icon: FileBadge,
            label: a.drugLicence.expired
                ? 'Drug licence has run out'
                : 'Drug licence runs out soon',
            value: new Intl.DateTimeFormat(
                locale.value === 'ta' ? 'ta-IN' : 'en-IN',
                { day: 'numeric', month: 'short', year: 'numeric' },
            ).format(new Date(`${a.drugLicence.until}T00:00:00`)),
            href: billSettingsEdit(),
            tone: 'warn',
        });
    }
    if (a.transfersWaiting > 0 && can('stock.manage')) {
        items.push({
            icon: ArrowLeftRight,
            label: 'Transfers to receive',
            value: String(a.transfersWaiting),
            href: transfersIndex({ query: { direction: 'in' } }),
            tone: 'warn',
        });
    }
    if (Number(a.customerDue) > 0) {
        items.push({
            icon: HandCoins,
            label: 'Customers owe',
            value: money(a.customerDue),
            href: receiptsIndex(),
            tone: 'plain',
        });
    }
    if (Number(a.supplierDue) > 0 && can('stock.manage')) {
        items.push({
            icon: Truck,
            label: 'You owe suppliers',
            value: money(a.supplierDue),
            href: purchasesIndex(),
            tone: 'plain',
        });
    }
    if (can('cash.manage')) {
        items.push({
            icon: Banknote,
            label: a.dayClosed
                ? 'Today is closed'
                : 'Cash expected in the drawer',
            value: a.expectedCash !== null ? money(a.expectedCash) : '✓',
            href: dayClosingIndex(),
            tone: 'plain',
        });
    }
    return items;
});

const topMax = computed(() =>
    Math.max(...(props.stats?.topItems ?? []).map((i) => Number(i.sales)), 1),
);
</script>

<template>
    <Head :title="t('Dashboard')" />

    <div class="mx-auto flex w-full max-w-6xl flex-col gap-6 p-4 md:p-6">
        <section class="flex flex-wrap items-end justify-between gap-4">
            <div class="flex flex-col gap-1">
                <p class="text-sm font-semibold text-saffron">
                    {{ t(greeting) }}, {{ user?.name }}
                </p>
                <h1
                    class="text-2xl font-extrabold tracking-tight text-balance md:text-3xl"
                >
                    <template v-if="store">{{ localName(store) }}</template>
                    <template v-else>Kallaa Billing</template>
                </h1>
                <p v-if="tenant?.account" class="text-sm text-muted-foreground">
                    {{ tenant.account.name }}
                </p>
            </div>
            <div class="flex gap-2">
                <Button v-if="can('billing.use')" as-child>
                    <Link :href="billingCreate()"
                        ><ShoppingCart class="size-4" />{{
                            t('New bill')
                        }}</Link
                    >
                </Button>
                <Button v-if="stats" variant="outline" as-child>
                    <Link :href="reportsIndex()"
                        ><ChartColumn class="size-4" />{{ t('Reports') }}</Link
                    >
                </Button>
            </div>
        </section>

        <section
            v-if="businessTypeOptions"
            class="flex flex-col gap-4 rounded-xl border-2 border-primary/40 bg-card p-5 shadow-xs"
            data-test="business-type-question"
        >
            <div>
                <h2 class="text-lg font-bold">
                    {{ t('What kind of business is this?') }}
                </h2>
                <p class="text-sm text-muted-foreground">
                    {{
                        t(
                            'One question, so Kallaa shows what you need and hides the rest. You can change it later under Business type.',
                        )
                    }}
                </p>
            </div>
            <BusinessTypePicker
                v-model="businessType"
                :options="businessTypeOptions"
            />
            <div>
                <Button
                    :disabled="!businessType || savingType"
                    data-test="answer-business-type"
                    @click="answerBusinessType"
                    >{{ t('Save') }}</Button
                >
            </div>
        </section>

        <template v-if="stats">
            <section class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <article
                    v-for="k in kpis"
                    :key="k.label"
                    class="flex flex-col gap-1 rounded-xl border bg-card p-4 shadow-xs"
                    :data-test="`kpi-${k.label}`"
                >
                    <p
                        class="text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                    >
                        {{ t(k.label) }}
                    </p>
                    <p class="text-xl font-extrabold tabular-nums sm:text-2xl">
                        {{ k.value }}
                    </p>
                    <p
                        class="flex flex-wrap items-center gap-x-2 text-xs text-muted-foreground"
                    >
                        <span
                            v-if="k.delta !== null"
                            class="inline-flex items-center font-semibold"
                            :class="
                                k.delta >= 0
                                    ? 'text-primary'
                                    : 'text-destructive'
                            "
                            ><ArrowUpRight
                                v-if="k.delta >= 0"
                                class="size-3.5"
                            /><ArrowDownRight v-else class="size-3.5" />{{
                                Math.abs(k.delta)
                            }}%</span
                        >
                        {{ k.sub }}
                    </p>
                </article>
            </section>

            <section class="grid gap-4 lg:grid-cols-[2fr_1fr]">
                <article class="rounded-xl border bg-card p-4 shadow-xs">
                    <h2 class="mb-2 font-bold">
                        {{ t('Sales for the last 14 days') }}
                    </h2>
                    <SalesTrendChart :days="stats.trend" />
                </article>
                <article class="rounded-xl border bg-card p-4 shadow-xs">
                    <h2 class="mb-3 font-bold">
                        {{ t('How customers paid today') }}
                    </h2>
                    <ul v-if="mixTotal > 0" class="flex flex-col gap-3 text-sm">
                        <li
                            v-for="(amount, kind) in stats.paymentMix"
                            :key="kind"
                        >
                            <div class="flex justify-between">
                                <span>{{
                                    kind === 'credit'
                                        ? t('Credit')
                                        : t(kindLabels[kind] ?? String(kind))
                                }}</span>
                                <span class="font-semibold tabular-nums">{{
                                    money(amount)
                                }}</span>
                            </div>
                            <div class="mt-1 h-1.5 rounded-full bg-muted">
                                <div
                                    class="h-1.5 rounded-full"
                                    :class="
                                        kind === 'credit'
                                            ? 'bg-saffron'
                                            : 'bg-primary'
                                    "
                                    :style="{
                                        width: `${(Number(amount) / mixTotal) * 100}%`,
                                    }"
                                />
                            </div>
                        </li>
                    </ul>
                    <p v-else class="text-sm text-muted-foreground">
                        {{ t('No bills yet today.') }}
                    </p>
                </article>
            </section>

            <section class="grid gap-4 lg:grid-cols-2">
                <article class="rounded-xl border bg-card p-4 shadow-xs">
                    <h2 class="mb-3 font-bold">{{ t('Needs attention') }}</h2>
                    <ul v-if="attention.length" class="divide-y">
                        <li v-for="a in attention" :key="a.label">
                            <Link
                                :href="a.href"
                                class="flex items-center gap-3 py-2.5 hover:text-primary"
                            >
                                <component
                                    :is="
                                        a.tone === 'warn'
                                            ? AlertTriangle
                                            : a.icon
                                    "
                                    class="size-4 shrink-0"
                                    :class="
                                        a.tone === 'warn'
                                            ? 'text-saffron'
                                            : 'text-muted-foreground'
                                    "
                                />
                                <span class="flex-1 text-sm">{{
                                    t(a.label)
                                }}</span>
                                <span class="font-semibold tabular-nums">{{
                                    a.value
                                }}</span>
                            </Link>
                        </li>
                    </ul>
                    <p v-else class="text-sm text-muted-foreground">
                        {{ t('All clear.') }}
                    </p>
                </article>
                <article class="rounded-xl border bg-card p-4 shadow-xs">
                    <h2 class="mb-3 font-bold">
                        {{ t('Best sellers, last 7 days') }}
                    </h2>
                    <ol
                        v-if="stats.topItems.length"
                        class="flex flex-col gap-3"
                    >
                        <li
                            v-for="item in stats.topItems"
                            :key="item.name"
                            class="text-sm"
                        >
                            <div class="flex justify-between gap-3">
                                <span class="truncate font-semibold">{{
                                    item.name
                                }}</span>
                                <span class="shrink-0 tabular-nums">{{
                                    money(item.sales)
                                }}</span>
                            </div>
                            <div class="mt-1 flex items-center gap-2">
                                <div class="h-1.5 flex-1 rounded-full bg-muted">
                                    <div
                                        class="h-1.5 rounded-full bg-primary"
                                        :style="{
                                            width: `${(Number(item.sales) / topMax) * 100}%`,
                                        }"
                                    />
                                </div>
                                <span
                                    class="w-20 text-right text-xs text-muted-foreground tabular-nums"
                                    >{{
                                        formatQuantity(
                                            item.qty,
                                            Number(item.qty) % 1 ? 3 : 0,
                                        )
                                    }}
                                    {{ item.unit }}</span
                                >
                            </div>
                        </li>
                    </ol>
                    <p v-else class="text-sm text-muted-foreground">
                        {{ t('Nothing sold in the last 7 days.') }}
                    </p>
                </article>
            </section>

            <section
                v-if="stats.stores.length"
                class="overflow-x-auto rounded-xl border bg-card shadow-xs"
            >
                <h2 class="border-b px-4 py-3 font-bold">
                    {{ t('All your stores') }}
                </h2>
                <table class="w-full min-w-[520px] text-sm">
                    <thead
                        class="bg-muted/60 text-left text-xs tracking-wide text-muted-foreground uppercase"
                    >
                        <tr>
                            <th class="px-4 py-2">{{ t('Store') }}</th>
                            <th class="px-4 py-2 text-right">
                                {{ t('Sales today') }}
                            </th>
                            <th class="px-4 py-2 text-right">
                                {{ t('Bills today') }}
                            </th>
                            <th class="px-4 py-2 text-right">
                                {{ t('This month') }}
                            </th>
                            <th class="w-24"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr v-for="s in stats.stores" :key="s.id">
                            <td class="px-4 py-2.5 font-semibold">
                                {{ s.name }}
                            </td>
                            <td class="px-4 py-2.5 text-right tabular-nums">
                                {{ money(s.today) }}
                            </td>
                            <td class="px-4 py-2.5 text-right tabular-nums">
                                {{ s.bills }}
                            </td>
                            <td class="px-4 py-2.5 text-right tabular-nums">
                                {{ money(s.month) }}
                            </td>
                            <td class="px-4 py-2.5 text-right">
                                <span
                                    v-if="s.id === store?.id"
                                    class="rounded-full bg-primary px-2 py-0.5 text-xs font-semibold text-primary-foreground"
                                    >{{ t('Current') }}</span
                                >
                                <button
                                    v-else
                                    type="button"
                                    class="text-xs font-semibold text-primary hover:underline"
                                    @click="router.post(switchMethod(s.id))"
                                >
                                    {{ t('Open') }}
                                </button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </section>
        </template>

        <section v-if="store" class="grid gap-4 md:grid-cols-3">
            <article
                class="flex flex-col gap-3 rounded-xl border bg-card p-5 shadow-xs"
            >
                <div
                    class="flex items-center gap-2 text-sm font-semibold text-muted-foreground"
                >
                    <Store class="size-4 text-primary" />
                    {{ t('You are working in') }}
                </div>
                <div>
                    <p class="text-lg font-bold">{{ store.name }}</p>
                    <p
                        v-if="store.name_ta"
                        class="text-sm text-muted-foreground"
                        lang="ta"
                    >
                        {{ store.name_ta }}
                    </p>
                    <p v-if="store.city" class="text-sm text-muted-foreground">
                        {{ store.city }}
                    </p>
                </div>
            </article>

            <article
                v-if="storeLoginCode"
                class="flex flex-col gap-3 rounded-xl border bg-card p-5 shadow-xs"
            >
                <div
                    class="flex items-center gap-2 text-sm font-semibold text-muted-foreground"
                >
                    <KeyRound class="size-4 text-primary" />
                    {{ t('Store login code') }}
                </div>
                <p
                    class="font-mono text-3xl font-semibold tracking-[0.2em]"
                    data-test="store-login-code"
                >
                    {{ storeLoginCode }}
                </p>
                <p class="text-sm text-muted-foreground">
                    {{
                        t(
                            'Staff enter this code with their username to log in.',
                        )
                    }}
                </p>
            </article>

            <article
                v-if="licence"
                class="flex flex-col gap-3 rounded-xl border p-5 shadow-xs"
                :class="{
                    'border-emerald-600/30 bg-emerald-50 dark:bg-emerald-950/30':
                        licenceTone === 'ok',
                    'border-amber-500/40 bg-amber-50 dark:bg-amber-950/30':
                        licenceTone === 'warn',
                    'border-red-500/40 bg-red-50 dark:bg-red-950/30':
                        licenceTone === 'bad',
                }"
            >
                <div
                    class="flex items-center gap-2 text-sm font-semibold text-muted-foreground"
                >
                    <CalendarClock class="size-4 text-primary" />
                    {{ t('Licence') }}
                </div>
                <p class="text-3xl font-extrabold tabular-nums">
                    {{
                        t(':days days left', {
                            days: Math.max(licence.daysLeft, 0),
                        })
                    }}
                </p>
                <div class="flex flex-col gap-1 text-sm text-muted-foreground">
                    <span>{{
                        t('Expires on :date', { date: expiresOn })
                    }}</span>
                    <span class="flex items-center gap-1.5">
                        <MonitorSmartphone class="size-3.5" />
                        {{
                            t('Up to :count billing counters', {
                                count: licence.maxDevices,
                            })
                        }}
                    </span>
                </div>
            </article>
        </section>
    </div>
</template>
