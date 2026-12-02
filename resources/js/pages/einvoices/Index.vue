<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Send } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { useTrans } from '@/composables/useTrans';
import { formatDate, formatMoney } from '@/lib/format';
import { index, send, sendWaiting } from '@/routes/einvoices';
import { index as gstIndex } from '@/routes/gst';
import { show as showSale } from '@/routes/sales';

type Row = {
    id: string;
    sale_id: string;
    doc_type: 'INV' | 'CRN';
    doc_number: string;
    doc_date: string;
    status: 'pending' | 'generated' | 'failed' | 'cancelled';
    customer: string | null;
    gstin: string | null;
    total: string | null;
    irn: string | null;
    ack_no: string | null;
    error: string | null;
    attempts: number;
    practice: boolean;
};

const props = defineProps<{
    enabled: boolean;
    live: boolean;
    status: 'waiting' | 'generated' | 'cancelled';
    counts: { waiting: number; generated: number; cancelled: number };
    rows: Row[];
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'E-invoices', href: index() }] },
});

const { t, locale } = useTrans();

const tabs = [
    ['waiting', 'To send'],
    ['generated', 'Registered'],
    ['cancelled', 'Cancelled'],
] as const;

function show(status: string): void {
    router.get(index(), { status }, { preserveScroll: true });
}
function sendOne(id: string): void {
    router.post(send(id).url, {}, { preserveScroll: true });
}
function sendAll(): void {
    router.post(sendWaiting().url, {}, { preserveScroll: true });
}
const statusLabel = {
    generated: 'Registered',
    pending: 'Waiting to send',
    failed: 'Not registered',
    cancelled: 'Cancelled',
};
</script>

<template>
    <Head :title="t('E-invoices')" />

    <div class="mx-auto flex w-full max-w-6xl flex-col gap-4 p-4 md:p-6">
        <header class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-extrabold tracking-tight">
                    {{ t('E-invoices') }}
                </h1>
                <p class="max-w-3xl text-sm text-muted-foreground">
                    {{
                        t(
                            'Bills and credit notes to customers with a GSTIN are registered with the e-invoice portal, which gives each an IRN and a signed QR code. A bill that could not be registered stays here until it is sent.',
                        )
                    }}
                </p>
            </div>
            <Button
                v-if="status === 'waiting' && counts.waiting > 0"
                data-test="einvoice-send-all"
                @click="sendAll"
                ><Send class="size-4" />{{
                    t('Send all waiting (:count)', { count: counts.waiting })
                }}</Button
            >
        </header>

        <p
            v-if="!enabled"
            class="rounded-lg border bg-muted/40 px-4 py-3 text-sm"
            data-test="einvoice-off"
        >
            {{ t('E-invoicing is switched off for this store.') }}
            <Link
                :href="gstIndex()"
                class="font-semibold text-primary underline"
                >{{ t('GST settings') }}</Link
            >
        </p>
        <p
            v-else-if="!live"
            class="rounded-lg border border-amber-500/30 bg-amber-500/5 px-4 py-3 text-sm"
            data-test="einvoice-practice"
        >
            {{
                t(
                    'Practice mode: Kallaa is not connected to an e-invoice portal yet. IRNs are worked out here and printed as "practice"; nothing is registered with GST.',
                )
            }}
        </p>

        <nav class="flex flex-wrap gap-1 border-b">
            <button
                v-for="[key, label] in tabs"
                :key="key"
                type="button"
                class="-mb-px border-b-2 px-3 py-2 text-sm font-semibold"
                :class="
                    key === props.status
                        ? 'border-primary text-primary'
                        : 'border-transparent text-muted-foreground hover:text-foreground'
                "
                @click="show(key)"
            >
                {{ t(label) }} ({{ counts[key] }})
            </button>
        </nav>

        <div class="overflow-x-auto rounded-xl border bg-card shadow-xs">
            <table
                class="w-full min-w-[760px] text-sm"
                data-test="einvoice-table"
            >
                <thead
                    class="bg-muted/60 text-left text-xs tracking-wide text-muted-foreground uppercase"
                >
                    <tr>
                        <th class="px-3 py-3">{{ t('Document') }}</th>
                        <th class="px-3 py-3">{{ t('Customer') }}</th>
                        <th class="px-3 py-3 text-right">{{ t('Total') }}</th>
                        <th class="px-3 py-3">{{ t('Status') }}</th>
                        <th class="px-3 py-3"></th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <tr v-for="r in rows" :key="r.id">
                        <td class="px-3 py-2">
                            <Link
                                :href="showSale(r.sale_id)"
                                class="font-semibold underline"
                                >{{ r.doc_number }}</Link
                            >
                            <span
                                v-if="r.doc_type === 'CRN'"
                                class="ml-1 text-xs text-muted-foreground"
                                >({{ t('Credit note') }})</span
                            >
                            <div class="text-xs text-muted-foreground">
                                {{ formatDate(r.doc_date, locale) }}
                            </div>
                        </td>
                        <td class="px-3 py-2">
                            {{ r.customer }}
                            <div class="text-xs text-muted-foreground">
                                {{ r.gstin }}
                            </div>
                        </td>
                        <td class="px-3 py-2 text-right tabular-nums">
                            {{
                                r.total
                                    ? formatMoney(r.total, locale, false)
                                    : ''
                            }}
                        </td>
                        <td class="px-3 py-2">
                            <span
                                :class="
                                    r.status === 'failed'
                                        ? 'font-semibold text-destructive'
                                        : ''
                                "
                                >{{ t(statusLabel[r.status]) }}</span
                            >
                            <span
                                v-if="r.practice && r.irn"
                                class="ml-1 text-xs text-amber-700 dark:text-amber-400"
                                >{{ t('practice') }}</span
                            >
                            <div
                                v-if="r.error"
                                class="max-w-md text-xs text-destructive"
                            >
                                {{ r.error }}
                            </div>
                            <div
                                v-if="r.ack_no"
                                class="text-xs text-muted-foreground"
                            >
                                {{ t('Ack no') }} {{ r.ack_no }}
                            </div>
                        </td>
                        <td class="px-3 py-2 text-right">
                            <Button
                                v-if="
                                    r.status === 'failed' ||
                                    r.status === 'pending'
                                "
                                size="sm"
                                variant="outline"
                                data-test="einvoice-send-one"
                                @click="sendOne(r.id)"
                                >{{ t('Send again') }}</Button
                            >
                        </td>
                    </tr>
                    <tr v-if="!rows.length">
                        <td
                            colspan="5"
                            class="px-4 py-10 text-center text-muted-foreground"
                        >
                            {{ t('Nothing here.') }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</template>
