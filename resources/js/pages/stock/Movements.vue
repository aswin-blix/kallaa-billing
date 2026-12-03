<script setup lang="ts">
import { Head, Link, router, setLayoutProps } from '@inertiajs/vue3';
import { X } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import Pagination from '@/components/Pagination.vue';
import ProductPicker from '@/components/ProductPicker.vue';
import type { PickedProduct } from '@/components/ProductPicker.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/composables/useTrans';
import { formatDateTime, formatMoney, formatQuantity } from '@/lib/format';
import { show as showProcessing } from '@/routes/processing';
import { show as showPurchase } from '@/routes/purchases';
import { index as stockIndex, movements } from '@/routes/stock';
import { show as showAdjustment } from '@/routes/stock/adjustments';
import { show as showTransfer } from '@/routes/transfers';

type Row = {
    id: string;
    moved_at: string;
    type: string;
    qty: string;
    unit_cost: string;
    value: string;
    qty_after: string;
    avg_cost_after: string;
    batch_no: string | null;
    expiry_date: string | null;
    reference: string | null;
    source_type: string | null;
    source_id: string | null;
    note: string | null;
    by: string | null;
    product: { id: string; code: string; name: string } | null;
    unit: string | null;
    decimals: number;
};

const props = defineProps<{
    rows: {
        data: Row[];
        total: number;
        last_page: number;
        links: { url: string | null; label: string; active: boolean }[];
    };
    filters: {
        product: string | null;
        type: string | null;
        from: string | null;
        to: string | null;
    };
    product: PickedProduct | null;
    types: string[];
}>();

const { t, locale } = useTrans();

watch(
    () => props.product?.id,
    () =>
        setLayoutProps({
            breadcrumbs: [
                { title: 'Stock balance', href: stockIndex() },
                {
                    title: props.product
                        ? props.product.name
                        : 'Stock movements',
                    href: movements(),
                },
            ],
        }),
    { immediate: true },
);

const typeLabels: Record<string, string> = {
    opening: 'Opening stock',
    purchase: 'Purchase',
    purchase_cancel: 'Purchase cancelled',
    purchase_return: 'Return to supplier',
    sale: 'Sale',
    sale_cancel: 'Bill cancelled',
    challan: 'Delivery challan',
    challan_cancel: 'Challan cancelled',
    sale_return: 'Sale return',
    adjustment: 'Stock count',
    wastage: 'Wastage',
    transfer_in: 'Transfer in',
    transfer_out: 'Transfer out',
    processing_in: 'Processing in',
    processing_out: 'Processing out',
};

const type = ref(props.filters.type ?? '');
const from = ref(props.filters.from ?? '');
const to = ref(props.filters.to ?? '');

function reload(productId: string | null = props.filters.product): void {
    router.get(
        movements(),
        {
            product: productId || undefined,
            type: type.value || undefined,
            from: from.value || undefined,
            to: to.value || undefined,
        },
        { preserveState: true, preserveScroll: true, replace: true },
    );
}
watch([type, from, to], () => reload());

const pick = (p: PickedProduct) => reload(p.id);
const showBalance = computed(() => props.product !== null);
</script>

<template>
    <Head :title="product ? product.name : t('Stock movements')" />

    <div class="mx-auto flex w-full max-w-7xl flex-col gap-5 p-4 md:p-6">
        <header>
            <h1 class="text-2xl font-extrabold tracking-tight">
                {{ product ? product.name : t('Stock movements') }}
            </h1>
            <p class="text-sm text-muted-foreground">
                {{ t('Every stock change in this store, newest first.') }}
            </p>
        </header>

        <div class="flex flex-wrap items-center gap-3">
            <div
                v-if="product"
                class="flex items-center gap-2 rounded-full border bg-card py-1 pr-1 pl-3 text-sm"
            >
                <span class="font-semibold">{{ product.name }}</span>
                <span class="text-muted-foreground">{{ product.code }}</span>
                <Button
                    variant="ghost"
                    size="icon"
                    class="size-7"
                    :aria-label="t('All products')"
                    @click="reload(null)"
                    ><X class="size-4"
                /></Button>
            </div>
            <div v-else class="min-w-60 flex-1">
                <ProductPicker
                    :placeholder="t('Filter by product')"
                    @pick="pick"
                />
            </div>
            <select
                v-model="type"
                class="h-9 rounded-md border border-input bg-card px-3 text-sm"
                :aria-label="t('Type')"
            >
                <option value="">{{ t('All types') }}</option>
                <option v-for="ty in types" :key="ty" :value="ty">
                    {{ t(typeLabels[ty] ?? ty) }}
                </option>
            </select>
            <label class="flex items-center gap-2 text-sm"
                >{{ t('From') }} <Input v-model="from" type="date" class="w-40"
            /></label>
            <label class="flex items-center gap-2 text-sm"
                >{{ t('To') }} <Input v-model="to" type="date" class="w-40"
            /></label>
        </div>

        <div class="overflow-x-auto rounded-xl border bg-card shadow-xs">
            <table class="w-full min-w-[900px] text-sm">
                <thead
                    class="bg-muted/60 text-left text-xs tracking-wide text-muted-foreground uppercase"
                >
                    <tr>
                        <th class="px-4 py-3">{{ t('When') }}</th>
                        <th v-if="!showBalance" class="px-4 py-3">
                            {{ t('Product') }}
                        </th>
                        <th class="px-4 py-3">{{ t('Type') }}</th>
                        <th class="px-4 py-3">{{ t('Reference') }}</th>
                        <th class="px-4 py-3 text-right">
                            {{ t('In / out') }}
                        </th>
                        <th class="px-4 py-3 text-right">{{ t('Cost') }}</th>
                        <th class="px-4 py-3 text-right">{{ t('Balance') }}</th>
                        <th class="px-4 py-3 text-right">
                            {{ t('Avg cost') }}
                        </th>
                        <th class="px-4 py-3">{{ t('By') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <tr v-for="m in rows.data" :key="m.id">
                        <td class="px-4 py-2.5 whitespace-nowrap">
                            {{ formatDateTime(m.moved_at, locale) }}
                        </td>
                        <td v-if="!showBalance" class="px-4 py-2.5">
                            <Link
                                v-if="m.product"
                                :href="
                                    movements({
                                        query: { product: m.product.id },
                                    })
                                "
                                class="font-semibold hover:underline"
                                >{{ m.product.name }}</Link
                            >
                            <p class="text-xs text-muted-foreground">
                                {{ m.product?.code }}
                            </p>
                        </td>
                        <td class="px-4 py-2.5">
                            {{ t(typeLabels[m.type] ?? m.type) }}
                            <p
                                v-if="m.batch_no || m.note"
                                class="text-xs text-muted-foreground"
                            >
                                <template v-if="m.batch_no"
                                    >{{ t('Batch') }}
                                    {{ m.batch_no }} </template
                                >{{ m.note }}
                            </p>
                        </td>
                        <td class="px-4 py-2.5 font-mono text-xs">
                            <Link
                                v-if="
                                    m.source_type === 'purchase' && m.source_id
                                "
                                :href="showPurchase(m.source_id)"
                                class="text-primary hover:underline"
                                >{{ m.reference }}</Link
                            >
                            <Link
                                v-else-if="
                                    m.source_type === 'stock_adjustment' &&
                                    m.source_id
                                "
                                :href="showAdjustment(m.source_id)"
                                class="text-primary hover:underline"
                                >{{ m.reference }}</Link
                            >
                            <Link
                                v-else-if="
                                    m.source_type === 'processing' &&
                                    m.source_id
                                "
                                :href="showProcessing(m.source_id)"
                                class="text-primary hover:underline"
                                >{{ m.reference }}</Link
                            >
                            <Link
                                v-else-if="
                                    m.source_type === 'stock_transfer' &&
                                    m.source_id
                                "
                                :href="showTransfer(m.source_id)"
                                class="text-primary hover:underline"
                                >{{ m.reference }}</Link
                            >
                            <template v-else>{{ m.reference ?? '—' }}</template>
                        </td>
                        <td
                            class="px-4 py-2.5 text-right font-semibold tabular-nums"
                            :class="
                                Number(m.qty) > 0
                                    ? 'text-primary'
                                    : 'text-destructive'
                            "
                        >
                            {{ Number(m.qty) > 0 ? '+' : ''
                            }}{{ formatQuantity(m.qty, m.decimals) }}
                            {{ m.unit }}
                        </td>
                        <td class="px-4 py-2.5 text-right tabular-nums">
                            {{ formatMoney(m.unit_cost, locale) }}
                        </td>
                        <td class="px-4 py-2.5 text-right tabular-nums">
                            {{ formatQuantity(m.qty_after, m.decimals) }}
                        </td>
                        <td
                            class="px-4 py-2.5 text-right text-muted-foreground tabular-nums"
                        >
                            {{ formatMoney(m.avg_cost_after, locale) }}
                        </td>
                        <td class="px-4 py-2.5 text-muted-foreground">
                            {{ m.by ?? '—' }}
                        </td>
                    </tr>
                    <tr v-if="rows.data.length === 0">
                        <td
                            :colspan="showBalance ? 8 : 9"
                            class="px-4 py-12 text-center text-muted-foreground"
                        >
                            {{ t('No stock movements yet.') }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <Pagination :links="rows.links" :last-page="rows.last_page" />
    </div>
</template>
