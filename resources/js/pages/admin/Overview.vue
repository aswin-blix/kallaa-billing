<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { AlertTriangle, Building2, Plus, ShieldCheck } from '@lucide/vue';
import { ref } from 'vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { useTrans } from '@/composables/useTrans';
import { daysUntil, licenceBadge } from '@/lib/admin';
import { formatDate, formatDateTime } from '@/lib/format';
import { dashboard } from '@/routes/admin';
import { create, show as showAccount } from '@/routes/admin/accounts';
import { renew, show as showStore } from '@/routes/admin/stores';

type Attention = {
    id: string;
    store_id: string;
    store: string | null;
    login_code: string | null;
    account: string | null;
    account_id: string;
    expires_on: string;
    days_left: number;
    status: string;
};
type Usage = {
    id: string;
    name: string;
    login_code: string;
    is_active: boolean;
    account_id: string;
    account: string;
    account_status: string;
    bills_30d: number;
    last_bill_at: string | null;
    counters: number;
    max_devices: number | null;
    expires_on: string | null;
    licence_status: string | null;
};
type AuditRow = {
    id: string;
    at: string;
    action: string;
    summary: string;
    by: string | null;
};

defineProps<{
    totals: {
        accounts: number;
        suspendedAccounts: number;
        stores: number;
        activeLicences: number;
        counters: number;
        bills30d: number;
    };
    attention: Attention[];
    usage: Usage[];
    recent: AuditRow[];
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Admin overview', href: dashboard() }] },
});

const { t, locale } = useTrans();

const renewing = ref<Attention | null>(null);
const months = ref(12);
const busy = ref(false);
function confirmRenew(): void {
    if (!renewing.value) return;
    busy.value = true;
    router.post(
        renew(renewing.value.store_id).url,
        { months: months.value },
        {
            preserveScroll: true,
            onSuccess: () => (renewing.value = null),
            onFinish: () => (busy.value = false),
        },
    );
}
</script>

<template>
    <Head :title="t('Admin overview')" />

    <div class="mx-auto flex w-full max-w-7xl flex-col gap-6 p-4 md:p-6">
        <header class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <p class="text-sm font-semibold text-saffron">
                    {{ t('Platform admin') }}
                </p>
                <h1 class="text-2xl font-extrabold tracking-tight">
                    {{ t('Admin overview') }}
                </h1>
                <p class="text-sm text-muted-foreground">
                    {{
                        t(
                            'Accounts, licences and how much each store is used. Shop money and bills stay private.',
                        )
                    }}
                </p>
            </div>
            <Button as-child data-test="new-account">
                <Link :href="create()"
                    ><Plus class="size-4" />{{ t('New account') }}</Link
                >
            </Button>
        </header>

        <section class="grid grid-cols-2 gap-3 md:grid-cols-3 lg:grid-cols-5">
            <article class="rounded-xl border bg-card p-4 shadow-xs">
                <p
                    class="text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                >
                    {{ t('Accounts') }}
                </p>
                <p class="text-2xl font-extrabold tabular-nums">
                    {{ totals.accounts }}
                </p>
                <p
                    v-if="totals.suspendedAccounts"
                    class="text-xs text-destructive"
                >
                    {{
                        t(':count suspended', {
                            count: totals.suspendedAccounts,
                        })
                    }}
                </p>
            </article>
            <article class="rounded-xl border bg-card p-4 shadow-xs">
                <p
                    class="text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                >
                    {{ t('Stores') }}
                </p>
                <p class="text-2xl font-extrabold tabular-nums">
                    {{ totals.stores }}
                </p>
            </article>
            <article class="rounded-xl border bg-card p-4 shadow-xs">
                <p
                    class="text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                >
                    {{ t('Active licences') }}
                </p>
                <p class="text-2xl font-extrabold tabular-nums">
                    {{ totals.activeLicences }}
                </p>
            </article>
            <article class="rounded-xl border bg-card p-4 shadow-xs">
                <p
                    class="text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                >
                    {{ t('Billing counters') }}
                </p>
                <p class="text-2xl font-extrabold tabular-nums">
                    {{ totals.counters }}
                </p>
            </article>
            <article class="rounded-xl border bg-card p-4 shadow-xs">
                <p
                    class="text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                >
                    {{ t('Bills, last 30 days') }}
                </p>
                <p class="text-2xl font-extrabold tabular-nums">
                    {{ totals.bills30d.toLocaleString('en-IN') }}
                </p>
            </article>
        </section>

        <section class="rounded-xl border bg-card shadow-xs">
            <h2 class="flex items-center gap-2 border-b px-4 py-3 font-bold">
                <AlertTriangle class="size-4 text-saffron" />{{
                    t('Licences to renew')
                }}
            </h2>
            <div v-if="attention.length" class="overflow-x-auto">
                <table class="w-full min-w-[640px] text-sm">
                    <thead
                        class="bg-muted/60 text-left text-xs tracking-wide text-muted-foreground uppercase"
                    >
                        <tr>
                            <th class="px-4 py-2">{{ t('Store') }}</th>
                            <th class="px-4 py-2">{{ t('Account') }}</th>
                            <th class="px-4 py-2">{{ t('Expires') }}</th>
                            <th class="px-4 py-2">{{ t('Status') }}</th>
                            <th class="w-32"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr v-for="a in attention" :key="a.id">
                            <td class="px-4 py-2.5">
                                <Link
                                    :href="showStore(a.store_id)"
                                    class="font-semibold hover:underline"
                                    >{{ a.store }}</Link
                                >
                                <span
                                    class="ml-1 font-mono text-xs text-muted-foreground"
                                    >{{ a.login_code }}</span
                                >
                            </td>
                            <td class="px-4 py-2.5">
                                <Link
                                    :href="showAccount(a.account_id)"
                                    class="hover:underline"
                                    >{{ a.account }}</Link
                                >
                            </td>
                            <td class="px-4 py-2.5 whitespace-nowrap">
                                {{ formatDate(a.expires_on, locale) }}
                            </td>
                            <td class="px-4 py-2.5">
                                <span
                                    class="rounded-full px-2 py-0.5 text-xs font-semibold"
                                    :class="
                                        licenceBadge(a.days_left, a.status).tone
                                    "
                                    >{{
                                        t(
                                            licenceBadge(a.days_left, a.status)
                                                .label,
                                            licenceBadge(a.days_left, a.status)
                                                .values,
                                        )
                                    }}</span
                                >
                            </td>
                            <td class="px-4 py-2.5 text-right">
                                <Button
                                    size="sm"
                                    variant="outline"
                                    data-test="quick-renew"
                                    @click="
                                        renewing = a;
                                        months = 12;
                                    "
                                >
                                    {{ t('Renew') }}
                                </Button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p
                v-else
                class="flex items-center gap-2 px-4 py-6 text-sm text-muted-foreground"
            >
                <ShieldCheck class="size-4 text-primary" />{{
                    t('No licence runs out in the next 14 days.')
                }}
            </p>
        </section>

        <section class="rounded-xl border bg-card shadow-xs">
            <h2 class="flex items-center gap-2 border-b px-4 py-3 font-bold">
                <Building2 class="size-4 text-primary" />{{
                    t('Stores and usage')
                }}
            </h2>
            <div class="overflow-x-auto">
                <table class="w-full min-w-[820px] text-sm">
                    <thead
                        class="bg-muted/60 text-left text-xs tracking-wide text-muted-foreground uppercase"
                    >
                        <tr>
                            <th class="px-4 py-2">{{ t('Account') }}</th>
                            <th class="px-4 py-2">{{ t('Store') }}</th>
                            <th class="px-4 py-2 text-right">
                                {{ t('Bills, 30 days') }}
                            </th>
                            <th class="px-4 py-2">{{ t('Last bill') }}</th>
                            <th class="px-4 py-2 text-right">
                                {{ t('Counters') }}
                            </th>
                            <th class="px-4 py-2">{{ t('Licence') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr
                            v-for="u in usage"
                            :key="u.id"
                            :class="
                                !u.is_active || u.account_status === 'suspended'
                                    ? 'text-muted-foreground'
                                    : ''
                            "
                        >
                            <td class="px-4 py-2.5">
                                <Link
                                    :href="showAccount(u.account_id)"
                                    class="hover:underline"
                                    >{{ u.account }}</Link
                                >
                                <span
                                    v-if="u.account_status === 'suspended'"
                                    class="ml-1 rounded-full bg-destructive/10 px-2 py-0.5 text-xs text-destructive"
                                    >{{ t('Suspended') }}</span
                                >
                            </td>
                            <td class="px-4 py-2.5">
                                <Link
                                    :href="showStore(u.id)"
                                    class="font-semibold hover:underline"
                                    >{{ u.name }}</Link
                                >
                                <span
                                    class="ml-1 font-mono text-xs text-muted-foreground"
                                    >{{ u.login_code }}</span
                                >
                            </td>
                            <td class="px-4 py-2.5 text-right tabular-nums">
                                {{ u.bills_30d.toLocaleString('en-IN') }}
                            </td>
                            <td class="px-4 py-2.5 whitespace-nowrap">
                                {{
                                    u.last_bill_at
                                        ? formatDateTime(u.last_bill_at, locale)
                                        : '—'
                                }}
                            </td>
                            <td class="px-4 py-2.5 text-right tabular-nums">
                                {{ u.counters }} / {{ u.max_devices ?? '—' }}
                            </td>
                            <td class="px-4 py-2.5">
                                <span
                                    class="rounded-full px-2 py-0.5 text-xs font-semibold"
                                    :class="
                                        licenceBadge(
                                            daysUntil(u.expires_on),
                                            u.licence_status,
                                        ).tone
                                    "
                                    >{{
                                        t(
                                            licenceBadge(
                                                daysUntil(u.expires_on),
                                                u.licence_status,
                                            ).label,
                                            licenceBadge(
                                                daysUntil(u.expires_on),
                                                u.licence_status,
                                            ).values,
                                        )
                                    }}</span
                                >
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="rounded-xl border bg-card shadow-xs">
            <h2 class="border-b px-4 py-3 font-bold">
                {{ t('Latest admin actions') }}
            </h2>
            <ul v-if="recent.length" class="divide-y text-sm">
                <li
                    v-for="r in recent"
                    :key="r.id"
                    class="flex flex-wrap justify-between gap-2 px-4 py-2.5"
                >
                    <span>{{ r.summary }}</span>
                    <span class="text-xs text-muted-foreground"
                        >{{ formatDateTime(r.at, locale)
                        }}<template v-if="r.by"> · {{ r.by }}</template></span
                    >
                </li>
            </ul>
            <p v-else class="px-4 py-6 text-sm text-muted-foreground">
                {{ t('Nothing yet.') }}
            </p>
        </section>
    </div>

    <Dialog
        :open="renewing !== null"
        @update:open="(v) => !v && (renewing = null)"
    >
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{
                    t('Renew :store', { store: renewing?.store ?? '' })
                }}</DialogTitle>
                <DialogDescription>
                    {{
                        t(
                            'Adds the months to the current expiry date, or to today if it has already expired.',
                        )
                    }}
                </DialogDescription>
            </DialogHeader>
            <select
                v-model.number="months"
                class="h-9 rounded-md border border-input bg-card px-3 text-sm"
            >
                <option v-for="m in [1, 3, 6, 12, 24]" :key="m" :value="m">
                    {{
                        m === 1
                            ? t('1 month')
                            : t(':count months', { count: m })
                    }}
                </option>
            </select>
            <DialogFooter>
                <Button variant="outline" @click="renewing = null">{{
                    t('Back')
                }}</Button>
                <Button
                    :disabled="busy"
                    data-test="confirm-renew"
                    @click="confirmRenew"
                    >{{ t('Renew') }}</Button
                >
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
