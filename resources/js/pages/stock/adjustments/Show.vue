<script setup lang="ts">
import { Head, Link, setLayoutProps } from '@inertiajs/vue3';
import { ArrowLeft } from '@lucide/vue';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import { useTrans } from '@/composables/useTrans';
import {
    formatDate,
    formatDateTime,
    formatMoney,
    formatQuantity,
} from '@/lib/format';
import { expiryText } from '@/lib/batches';
import { reasonLabels } from '@/lib/stock';
import { movements } from '@/routes/stock';
import { index, show } from '@/routes/stock/adjustments';

type Item = {
    id: string;
    product: { id: string; code: string; name: string } | null;
    batch: { batch_no: string | null; expiry_date: string | null } | null;
    unit: string | null;
    decimals: number;
    qty_before: string;
    counted_qty: string | null;
    qty: string;
    unit_cost: string;
    value: string;
    reason: string | null;
};

const props = defineProps<{
    adjustment: {
        id: string;
        number: string;
        kind: 'count' | 'wastage';
        adjusted_on: string;
        value: string;
        notes: string | null;
        by: string | null;
        created_at: string;
        items: Item[];
    };
}>();

const { t, locale } = useTrans();
const money = (v: string | number) => formatMoney(v, locale.value);
const isCount = computed(() => props.adjustment.kind === 'count');

setLayoutProps({
    breadcrumbs: [
        {
            title: isCount.value ? 'Stock counts' : 'Wastage',
            href: index({ query: { kind: props.adjustment.kind } }),
        },
        { title: props.adjustment.number, href: show(props.adjustment.id) },
    ],
});

const signed = (v: string, decimals: number) =>
    (Number(v) > 0 ? '+' : '') + formatQuantity(v, decimals);
</script>

<template>
    <Head :title="adjustment.number" />

    <div class="mx-auto flex w-full max-w-5xl flex-col gap-5 p-4 md:p-6">
        <header class="flex flex-wrap items-start justify-between gap-4">
            <div>
                <p class="text-sm text-muted-foreground">
                    {{ isCount ? t('Stock count') : t('Wastage') }}
                </p>
                <h1 class="font-mono text-2xl font-extrabold tracking-tight">
                    {{ adjustment.number }}
                </h1>
                <p class="text-sm text-muted-foreground">
                    {{ formatDate(adjustment.adjusted_on, locale) }}
                    <template v-if="adjustment.by">
                        · {{ adjustment.by }}</template
                    >
                    · {{ t('saved') }}
                    {{ formatDateTime(adjustment.created_at, locale) }}
                </p>
                <p v-if="adjustment.notes" class="mt-1 text-sm">
                    {{ adjustment.notes }}
                </p>
            </div>
            <div class="text-right">
                <p
                    class="text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                >
                    {{ isCount ? t('Net difference') : t('Value') }}
                </p>
                <p
                    class="text-2xl font-extrabold tabular-nums"
                    :class="
                        Number(adjustment.value) < 0 ? 'text-destructive' : ''
                    "
                >
                    {{ money(adjustment.value) }}
                </p>
            </div>
        </header>

        <div class="overflow-x-auto rounded-xl border bg-card shadow-xs">
            <table class="w-full min-w-[640px] text-sm">
                <thead
                    class="bg-muted/60 text-left text-xs tracking-wide text-muted-foreground uppercase"
                >
                    <tr>
                        <th class="px-4 py-3">{{ t('Product') }}</th>
                        <th class="px-4 py-3 text-right">
                            {{ t('In stock') }}
                        </th>
                        <th v-if="isCount" class="px-4 py-3 text-right">
                            {{ t('Counted') }}
                        </th>
                        <th v-else class="px-4 py-3">{{ t('Reason') }}</th>
                        <th class="px-4 py-3 text-right">
                            {{ t('In / out') }}
                        </th>
                        <th class="px-4 py-3 text-right">{{ t('Cost') }}</th>
                        <th class="px-4 py-3 text-right">{{ t('Value') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <tr v-for="i in adjustment.items" :key="i.id">
                        <td class="px-4 py-2.5">
                            <Link
                                v-if="i.product"
                                :href="
                                    movements({
                                        query: { product: i.product.id },
                                    })
                                "
                                class="font-semibold hover:underline"
                                >{{ i.product.name }}</Link
                            >
                            <p class="text-xs text-muted-foreground">
                                {{ i.product?.code }}
                                <template v-if="i.batch">
                                    ·
                                    <template v-if="i.batch.batch_no"
                                        >{{ t('Batch') }}
                                        {{ i.batch.batch_no }} ·
                                        {{ t('Exp') }}
                                        {{
                                            expiryText(i.batch.expiry_date)
                                        }}</template
                                    >
                                    <template v-else>{{
                                        t('No batch')
                                    }}</template>
                                </template>
                            </p>
                        </td>
                        <td
                            class="px-4 py-2.5 text-right text-muted-foreground tabular-nums"
                        >
                            {{ formatQuantity(i.qty_before, i.decimals) }}
                            {{ i.unit }}
                        </td>
                        <td
                            v-if="isCount"
                            class="px-4 py-2.5 text-right tabular-nums"
                        >
                            {{ formatQuantity(i.counted_qty ?? 0, i.decimals) }}
                        </td>
                        <td v-else class="px-4 py-2.5">
                            {{
                                t(
                                    reasonLabels[i.reason ?? ''] ??
                                        i.reason ??
                                        '',
                                )
                            }}
                        </td>
                        <td
                            class="px-4 py-2.5 text-right font-semibold tabular-nums"
                            :class="
                                Number(i.qty) < 0
                                    ? 'text-destructive'
                                    : Number(i.qty) > 0
                                      ? 'text-primary'
                                      : 'text-muted-foreground'
                            "
                        >
                            {{
                                Number(i.qty) === 0
                                    ? t('No change')
                                    : signed(i.qty, i.decimals)
                            }}
                        </td>
                        <td class="px-4 py-2.5 text-right tabular-nums">
                            {{ money(i.unit_cost) }}
                        </td>
                        <td class="px-4 py-2.5 text-right tabular-nums">
                            {{ money(i.value) }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div>
            <Button variant="outline" as-child>
                <Link :href="index({ query: { kind: adjustment.kind } })"
                    ><ArrowLeft class="size-4" />{{ t('Back') }}</Link
                >
            </Button>
        </div>
    </div>
</template>
