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
import { index, show } from '@/routes/processing';
import { movements } from '@/routes/stock';

type Item = {
    id: string;
    direction: 'in' | 'out';
    product: { id: string; code: string; name: string } | null;
    unit: string | null;
    decimals: number;
    qty: string;
    unit_cost: string;
    value: string;
    cost_share_pct: string | null;
};

const props = defineProps<{
    processing: {
        id: string;
        number: string;
        processed_on: string;
        input_qty: string;
        output_qty: string;
        input_value: string;
        yield_pct: string;
        notes: string | null;
        by: string | null;
        created_at: string;
        items: Item[];
    };
}>();

const { t, locale } = useTrans();
const money = (v: string | number) => formatMoney(v, locale.value);

setLayoutProps({
    breadcrumbs: [
        { title: 'Processing / yield', href: index() },
        { title: props.processing.number, href: show(props.processing.id) },
    ],
});

const sides = computed(() => [
    {
        key: 'in',
        title: 'Used',
        items: props.processing.items.filter((i) => i.direction === 'in'),
    },
    {
        key: 'out',
        title: 'Made',
        items: props.processing.items.filter((i) => i.direction === 'out'),
    },
]);
</script>

<template>
    <Head :title="processing.number" />

    <div class="mx-auto flex w-full max-w-4xl flex-col gap-5 p-4 md:p-6">
        <header class="flex flex-wrap items-start justify-between gap-4">
            <div>
                <p class="text-sm text-muted-foreground">
                    {{ t('Processing') }}
                </p>
                <h1 class="font-mono text-2xl font-extrabold tracking-tight">
                    {{ processing.number }}
                </h1>
                <p class="text-sm text-muted-foreground">
                    {{ formatDate(processing.processed_on, locale) }}
                    <template v-if="processing.by">
                        · {{ processing.by }}</template
                    >
                    · {{ t('saved') }}
                    {{ formatDateTime(processing.created_at, locale) }}
                </p>
                <p v-if="processing.notes" class="mt-1 text-sm">
                    {{ processing.notes }}
                </p>
            </div>
            <div class="flex gap-6 text-right">
                <div>
                    <p
                        class="text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                    >
                        {{ t('Cost') }}
                    </p>
                    <p class="text-2xl font-extrabold tabular-nums">
                        {{ money(processing.input_value) }}
                    </p>
                </div>
                <div>
                    <p
                        class="text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                    >
                        {{ t('Yield') }}
                    </p>
                    <p class="text-2xl font-extrabold tabular-nums">
                        {{ Number(processing.yield_pct).toFixed(1) }}%
                    </p>
                </div>
            </div>
        </header>

        <section
            v-for="side in sides"
            :key="side.key"
            class="overflow-x-auto rounded-xl border bg-card shadow-xs"
        >
            <h2 class="border-b px-4 py-3 font-bold">{{ t(side.title) }}</h2>
            <table class="w-full min-w-[560px] text-sm">
                <thead
                    class="bg-muted/60 text-left text-xs tracking-wide text-muted-foreground uppercase"
                >
                    <tr>
                        <th class="px-4 py-2">{{ t('Product') }}</th>
                        <th class="px-4 py-2 text-right">
                            {{ t('Quantity') }}
                        </th>
                        <th
                            v-if="side.key === 'out'"
                            class="px-4 py-2 text-right"
                        >
                            {{ t('Cost share') }}
                        </th>
                        <th class="px-4 py-2 text-right">
                            {{ t('Cost / unit') }}
                        </th>
                        <th class="px-4 py-2 text-right">{{ t('Value') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <tr v-for="i in side.items" :key="i.id">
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
                            </p>
                        </td>
                        <td class="px-4 py-2.5 text-right tabular-nums">
                            {{ formatQuantity(i.qty, i.decimals) }}
                            {{ i.unit }}
                        </td>
                        <td
                            v-if="side.key === 'out'"
                            class="px-4 py-2.5 text-right tabular-nums"
                        >
                            {{ Number(i.cost_share_pct ?? 0).toFixed(2) }}%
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
        </section>

        <div>
            <Button variant="outline" as-child>
                <Link :href="index()"
                    ><ArrowLeft class="size-4" />{{ t('Back') }}</Link
                >
            </Button>
        </div>
    </div>
</template>
