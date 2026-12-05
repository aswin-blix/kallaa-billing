<script setup lang="ts">
import { Head, Link, setLayoutProps } from '@inertiajs/vue3';
import { ArrowLeft } from '@lucide/vue';
import { computed } from 'vue';
import ReturnItemsForm from '@/components/ReturnItemsForm.vue';
import type { ReturnFormLine } from '@/components/ReturnItemsForm.vue';
import { Button } from '@/components/ui/button';
import { useTrans } from '@/composables/useTrans';
import { dec, toText } from '@/lib/decimal';
import { formatDate, formatMoney, formatQuantity } from '@/lib/format';
import { index, show } from '@/routes/purchases';
import { store } from '@/routes/purchases/return';

const props = defineProps<{
    purchase: {
        id: string;
        number: string;
        purchase_date: string;
        supplier: string;
        supplier_invoice_no: string | null;
        grand_total: string;
        returned_amount: string;
        balance_due: string;
    };
    lines: {
        id: string;
        name: string;
        qty: string;
        free_qty: string;
        returned_qty: string;
        line_total: string;
        returned_total: string;
        unit: string | null;
        decimals: number;
        pack_unit?: string | null;
        pack_size?: string | null;
        free_label?: string;
        batch_no: string | null;
    }[];
    paymentMethods: { id: string; name: string; kind: string }[];
}>();

const { t, locale } = useTrans();

setLayoutProps({
    breadcrumbs: [
        { title: 'Purchases', href: index() },
        { title: props.purchase.number, href: show(props.purchase.id) },
    ],
});

const lines = computed<ReturnFormLine[]>(() =>
    props.lines.map((l) => {
        const notes: string[] = [];
        if (Number(l.free_qty) > 0) {
            notes.push(
                t(':qty free', {
                    qty: l.free_label ?? formatQuantity(l.free_qty, l.decimals),
                }),
            );
        }
        if (l.batch_no) notes.push(`${t('Batch')} ${l.batch_no}`);
        return {
            id: l.id,
            name: l.name,
            note: notes.join(' · ') || null,
            base: l.qty,
            limit: toText(dec(l.qty, 3) + dec(l.free_qty, 3), 3),
            returned_qty: l.returned_qty,
            line_total: l.line_total,
            returned_total: l.returned_total,
            unit: l.unit,
            decimals: l.decimals,
            pack_unit: l.pack_unit,
            pack_size: l.pack_size,
            can_restock: false,
        };
    }),
);
</script>

<template>
    <Head :title="t('Return items')" />

    <div class="mx-auto flex w-full max-w-3xl flex-col gap-4 p-4 md:p-6">
        <header class="flex items-center gap-3">
            <Button variant="ghost" size="icon" as-child
                ><Link :href="show(purchase.id)" :aria-label="t('Back')"
                    ><ArrowLeft class="size-4" /></Link
            ></Button>
            <div>
                <h1 class="text-2xl font-extrabold tracking-tight">
                    {{ t('Return to supplier') }}
                </h1>
                <p class="text-sm text-muted-foreground">
                    {{ t('Purchase') }}
                    <span class="font-mono font-semibold">{{
                        purchase.number
                    }}</span>
                    · {{ formatDate(purchase.purchase_date, locale) }} ·
                    {{ purchase.supplier }}
                    <template v-if="purchase.supplier_invoice_no">
                        ({{ purchase.supplier_invoice_no }})</template
                    >
                    · {{ formatMoney(purchase.grand_total, locale) }}
                    <template v-if="Number(purchase.balance_due) > 0">
                        ·
                        {{
                            t(':amount still to pay', {
                                amount: formatMoney(
                                    purchase.balance_due,
                                    locale,
                                ),
                            })
                        }}</template
                    >
                </p>
            </div>
        </header>

        <ReturnItemsForm
            kind="purchase"
            :lines="lines"
            :totals="purchase"
            :payment-methods="paymentMethods"
            :submit-url="store(purchase.id).url"
            :back-href="show(purchase.id).url"
        />
    </div>
</template>
