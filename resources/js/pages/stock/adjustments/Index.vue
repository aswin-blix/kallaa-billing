<script setup lang="ts">
import { Head, Link, router, setLayoutProps } from '@inertiajs/vue3';
import { ClipboardCheck, Plus, Trash2 } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import Pagination from '@/components/Pagination.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/composables/useTrans';
import { formatDate, formatMoney } from '@/lib/format';
import { reasonLabels } from '@/lib/stock';
import { create, index, show } from '@/routes/stock/adjustments';

type Row = {
    id: string;
    number: string;
    adjusted_on: string;
    item_count: number;
    value: string;
    notes: string | null;
    by: string | null;
};

const props = defineProps<{
    kind: 'count' | 'wastage';
    adjustments: {
        data: Row[];
        last_page: number;
        links: { url: string | null; label: string; active: boolean }[];
    };
    filters: { from: string; to: string };
    total: string;
    byReason: { reason: string; total: string }[];
}>();

const { t, locale } = useTrans();
const money = (v: string | number) => formatMoney(v, locale.value);
const isCount = computed(() => props.kind === 'count');
const title = computed(() => (isCount.value ? 'Stock counts' : 'Wastage'));

watch(
    () => props.kind,
    (kind) =>
        setLayoutProps({
            breadcrumbs: [
                { title: title.value, href: index({ query: { kind } }) },
            ],
        }),
    { immediate: true },
);

const from = ref(props.filters.from);
const to = ref(props.filters.to);
watch([from, to], () =>
    router.get(
        index(),
        {
            kind: props.kind,
            from: from.value || undefined,
            to: to.value || undefined,
        },
        { preserveState: true, preserveScroll: true, replace: true },
    ),
);
</script>

<template>
    <Head :title="t(title)" />

    <div class="mx-auto flex w-full max-w-6xl flex-col gap-5 p-4 md:p-6">
        <header class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1
                    class="flex items-center gap-2 text-2xl font-extrabold tracking-tight"
                >
                    <ClipboardCheck
                        v-if="isCount"
                        class="size-6 text-primary"
                    />
                    <Trash2 v-else class="size-6 text-primary" />
                    {{ t(title) }}
                </h1>
                <p class="text-sm text-muted-foreground">
                    {{
                        isCount
                            ? t(
                                  'Count the shelf and Kallaa sets the stock to match. The difference is recorded at cost.',
                              )
                            : t(
                                  'Expired, damaged or spoiled stock taken off the shelf, at cost.',
                              )
                    }}
                </p>
            </div>
            <Button as-child data-test="new-adjustment">
                <Link :href="create({ query: { kind } })"
                    ><Plus class="size-4" />{{
                        isCount ? t('New stock count') : t('Record wastage')
                    }}</Link
                >
            </Button>
        </header>

        <div class="grid gap-3 md:grid-cols-[1fr_2fr]">
            <div class="rounded-xl border bg-card p-4 shadow-xs">
                <p
                    class="text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                >
                    {{
                        isCount
                            ? t('Net difference in this period')
                            : t('Wasted in this period')
                    }}
                </p>
                <p
                    class="text-2xl font-extrabold tabular-nums"
                    :class="Number(total) < 0 ? 'text-destructive' : ''"
                >
                    {{ money(total) }}
                </p>
            </div>
            <div
                v-if="!isCount"
                class="rounded-xl border bg-card p-4 shadow-xs"
            >
                <p
                    class="mb-2 text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                >
                    {{ t('By reason') }}
                </p>
                <div v-if="byReason.length" class="flex flex-wrap gap-2">
                    <span
                        v-for="r in byReason"
                        :key="r.reason"
                        class="rounded-full bg-muted px-3 py-1 text-sm"
                        >{{ t(reasonLabels[r.reason] ?? r.reason) }}
                        <b class="tabular-nums">{{ money(r.total) }}</b></span
                    >
                </div>
                <p v-else class="text-sm text-muted-foreground">—</p>
            </div>
        </div>

        <div class="flex flex-wrap items-center gap-3">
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
        </div>

        <div class="overflow-x-auto rounded-xl border bg-card shadow-xs">
            <table class="w-full min-w-[560px] text-sm">
                <thead
                    class="bg-muted/60 text-left text-xs tracking-wide text-muted-foreground uppercase"
                >
                    <tr>
                        <th class="px-4 py-3">{{ t('Date') }}</th>
                        <th class="px-4 py-3">{{ t('Number') }}</th>
                        <th class="px-4 py-3 text-right">{{ t('Items') }}</th>
                        <th class="px-4 py-3 text-right">{{ t('Value') }}</th>
                        <th class="px-4 py-3">{{ t('By') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <tr
                        v-for="a in adjustments.data"
                        :key="a.id"
                        class="cursor-pointer hover:bg-muted/40"
                        @click="router.visit(show(a.id))"
                    >
                        <td class="px-4 py-2.5 whitespace-nowrap">
                            {{ formatDate(a.adjusted_on, locale) }}
                        </td>
                        <td class="px-4 py-2.5">
                            <Link
                                :href="show(a.id)"
                                class="font-mono text-xs font-semibold text-primary hover:underline"
                                >{{ a.number }}</Link
                            >
                            <span
                                v-if="a.notes"
                                class="block text-xs text-muted-foreground"
                                >{{ a.notes }}</span
                            >
                        </td>
                        <td class="px-4 py-2.5 text-right tabular-nums">
                            {{ a.item_count }}
                        </td>
                        <td
                            class="px-4 py-2.5 text-right font-semibold tabular-nums"
                            :class="
                                Number(a.value) < 0 ? 'text-destructive' : ''
                            "
                        >
                            {{ money(a.value) }}
                        </td>
                        <td class="px-4 py-2.5 text-muted-foreground">
                            {{ a.by ?? '—' }}
                        </td>
                    </tr>
                    <tr v-if="!adjustments.data.length">
                        <td
                            colspan="5"
                            class="px-4 py-12 text-center text-muted-foreground"
                        >
                            {{
                                isCount
                                    ? t('No stock counts in this period.')
                                    : t('No wastage in this period.')
                            }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <Pagination
            :links="adjustments.links"
            :last-page="adjustments.last_page"
        />
    </div>
</template>
