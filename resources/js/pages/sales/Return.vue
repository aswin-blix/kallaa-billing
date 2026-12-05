<script setup lang="ts">
import { Head, Link, setLayoutProps } from '@inertiajs/vue3';
import { ArrowLeft } from '@lucide/vue';
import { computed } from 'vue';
import ReturnItemsForm from '@/components/ReturnItemsForm.vue';
import type { ReturnFormLine } from '@/components/ReturnItemsForm.vue';
import { Button } from '@/components/ui/button';
import { useTrans } from '@/composables/useTrans';
import { formatDateTime, formatMoney } from '@/lib/format';
import { index, show } from '@/routes/sales';
import { store } from '@/routes/sales/return';

const props = defineProps<{
    sale: {
        id: string;
        number: string;
        sold_at: string;
        customer_name: string | null;
        grand_total: string;
        paid_amount: string;
        returned_amount: string;
        balance_due: string;
    };
    lines: {
        id: string;
        name: string;
        name_ta: string | null;
        qty: string;
        returned_qty: string;
        rate: string;
        line_total: string;
        returned_total: string;
        unit: string | null;
        decimals: number;
        pack_unit?: string | null;
        pack_size?: string | null;
        rate_unit?: string | null;
        can_restock: boolean;
    }[];
    paymentMethods: { id: string; name: string; kind: string }[];
}>();

const { t, locale } = useTrans();

setLayoutProps({
    breadcrumbs: [
        { title: 'Bills', href: index() },
        { title: props.sale.number, href: show(props.sale.id) },
    ],
});

const lines = computed<ReturnFormLine[]>(() =>
    props.lines.map((l) => ({
        id: l.id,
        name: l.name,
        name_ta: l.name_ta,
        note: `@ ${formatMoney(l.rate, locale.value)}${l.rate_unit ? ` / ${l.rate_unit}` : ''}`,
        base: l.qty,
        limit: l.qty,
        returned_qty: l.returned_qty,
        line_total: l.line_total,
        returned_total: l.returned_total,
        unit: l.unit,
        decimals: l.decimals,
        pack_unit: l.pack_unit,
        pack_size: l.pack_size,
        can_restock: l.can_restock,
    })),
);
</script>

<template>
    <Head :title="t('Return items')" />

    <div class="mx-auto flex w-full max-w-3xl flex-col gap-4 p-4 md:p-6">
        <header class="flex items-center gap-3">
            <Button variant="ghost" size="icon" as-child
                ><Link :href="show(sale.id)" :aria-label="t('Back')"
                    ><ArrowLeft class="size-4" /></Link
            ></Button>
            <div>
                <h1 class="text-2xl font-extrabold tracking-tight">
                    {{ t('Return items') }}
                </h1>
                <p class="text-sm text-muted-foreground">
                    {{ t('Bill') }}
                    <span class="font-mono font-semibold">{{
                        sale.number
                    }}</span>
                    · {{ formatDateTime(sale.sold_at, locale) }} ·
                    {{ sale.customer_name ?? t('Walk-in') }} ·
                    {{ formatMoney(sale.grand_total, locale) }}
                    <template v-if="Number(sale.balance_due) > 0">
                        ·
                        {{
                            t(':amount still owed', {
                                amount: formatMoney(sale.balance_due, locale),
                            })
                        }}</template
                    >
                </p>
            </div>
        </header>

        <ReturnItemsForm
            kind="sale"
            :lines="lines"
            :totals="sale"
            :payment-methods="paymentMethods"
            :submit-url="store(sale.id).url"
            :back-href="show(sale.id).url"
        />
    </div>
</template>
