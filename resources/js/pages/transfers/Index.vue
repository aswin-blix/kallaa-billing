<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { ArrowLeftRight, Plus } from '@lucide/vue';
import { ref, watch } from 'vue';
import Pagination from '@/components/Pagination.vue';
import { Button } from '@/components/ui/button';
import { useTrans } from '@/composables/useTrans';
import { formatDate, formatMoney } from '@/lib/format';
import { transferStatus } from '@/lib/transfers';
import { create, index, show } from '@/routes/transfers';

type Row = {
    id: string;
    number: string;
    status: string;
    direction: 'in' | 'out';
    sent_on: string;
    from: string | null;
    to: string | null;
    item_count: number;
    value: string;
    by: string | null;
};

const props = defineProps<{
    transfers: {
        data: Row[];
        last_page: number;
        links: { url: string | null; label: string; active: boolean }[];
    };
    filters: { direction: 'all' | 'in' | 'out'; status: string | null };
    waiting: number;
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Transfers', href: index() }] },
});

const { t, locale } = useTrans();
const direction = ref(props.filters.direction);
const status = ref(props.filters.status ?? '');
watch([direction, status], () =>
    router.get(
        index(),
        {
            direction: direction.value === 'all' ? undefined : direction.value,
            status: status.value || undefined,
        },
        { preserveState: true, preserveScroll: true, replace: true },
    ),
);
</script>

<template>
    <Head :title="t('Transfers')" />

    <div class="mx-auto flex w-full max-w-6xl flex-col gap-5 p-4 md:p-6">
        <header class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1
                    class="flex items-center gap-2 text-2xl font-extrabold tracking-tight"
                >
                    <ArrowLeftRight class="size-6 text-primary" />{{
                        t('Transfers')
                    }}
                </h1>
                <p class="text-sm text-muted-foreground">
                    {{
                        t(
                            'Stock sent between your stores. The receiving store adds it to its stock when it arrives.',
                        )
                    }}
                </p>
            </div>
            <Button as-child data-test="new-transfer">
                <Link :href="create()"
                    ><Plus class="size-4" />{{ t('Send stock') }}</Link
                >
            </Button>
        </header>

        <div
            v-if="waiting > 0"
            class="rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-500/40 dark:bg-amber-500/10 dark:text-amber-200"
        >
            {{
                waiting === 1
                    ? t('1 transfer is waiting to be received here.')
                    : t(':count transfers are waiting to be received here.', {
                          count: waiting,
                      })
            }}
        </div>

        <div class="flex flex-wrap items-center gap-3">
            <div class="inline-flex rounded-lg border bg-card p-0.5 text-sm">
                <button
                    v-for="d in ['all', 'in', 'out'] as const"
                    :key="d"
                    type="button"
                    class="rounded-md px-3 py-1.5"
                    :class="
                        direction === d
                            ? 'bg-primary text-primary-foreground'
                            : 'text-muted-foreground hover:text-foreground'
                    "
                    @click="direction = d"
                >
                    {{
                        d === 'all'
                            ? t('All')
                            : d === 'in'
                              ? t('Coming in')
                              : t('Sent out')
                    }}
                </button>
            </div>
            <select
                v-model="status"
                class="h-9 rounded-md border border-input bg-card px-3 text-sm"
                :aria-label="t('Status')"
            >
                <option value="">{{ t('Any status') }}</option>
                <option
                    v-for="(s, key) in transferStatus"
                    :key="key"
                    :value="key"
                >
                    {{ t(s.label) }}
                </option>
            </select>
        </div>

        <div class="overflow-x-auto rounded-xl border bg-card shadow-xs">
            <table class="w-full min-w-[680px] text-sm">
                <thead
                    class="bg-muted/60 text-left text-xs tracking-wide text-muted-foreground uppercase"
                >
                    <tr>
                        <th class="px-4 py-3">{{ t('Date') }}</th>
                        <th class="px-4 py-3">{{ t('From → To') }}</th>
                        <th class="px-4 py-3">{{ t('Status') }}</th>
                        <th class="px-4 py-3 text-right">{{ t('Items') }}</th>
                        <th class="px-4 py-3 text-right">{{ t('Value') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <tr
                        v-for="tr in transfers.data"
                        :key="tr.id"
                        class="cursor-pointer hover:bg-muted/40"
                        @click="router.visit(show(tr.id))"
                    >
                        <td class="px-4 py-2.5 whitespace-nowrap">
                            {{ formatDate(tr.sent_on, locale) }}
                            <Link
                                :href="show(tr.id)"
                                class="block font-mono text-xs text-primary hover:underline"
                                >{{ tr.number }}</Link
                            >
                        </td>
                        <td class="px-4 py-2.5">
                            <span
                                :class="
                                    tr.direction === 'out'
                                        ? 'font-semibold'
                                        : ''
                                "
                                >{{ tr.from }}</span
                            >
                            →
                            <span
                                :class="
                                    tr.direction === 'in' ? 'font-semibold' : ''
                                "
                                >{{ tr.to }}</span
                            >
                        </td>
                        <td class="px-4 py-2.5">
                            <span
                                class="rounded-full px-2 py-0.5 text-xs font-semibold"
                                :class="transferStatus[tr.status]?.tone"
                                >{{
                                    t(
                                        transferStatus[tr.status]?.label ??
                                            tr.status,
                                    )
                                }}</span
                            >
                        </td>
                        <td class="px-4 py-2.5 text-right tabular-nums">
                            {{ tr.item_count }}
                        </td>
                        <td class="px-4 py-2.5 text-right tabular-nums">
                            {{ formatMoney(tr.value, locale) }}
                        </td>
                    </tr>
                    <tr v-if="!transfers.data.length">
                        <td
                            colspan="5"
                            class="px-4 py-12 text-center text-muted-foreground"
                        >
                            {{ t('No transfers yet.') }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <Pagination :links="transfers.links" :last-page="transfers.last_page" />
    </div>
</template>
