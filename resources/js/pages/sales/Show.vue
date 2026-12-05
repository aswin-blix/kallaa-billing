<script setup lang="ts">
import { Head, Link, router, setLayoutProps } from '@inertiajs/vue3';
import {
    ArrowLeft,
    Ban,
    HandCoins,
    MessageCircle,
    Plus,
    Printer,
    Undo2,
} from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/composables/useTrans';
import {
    formatDate,
    formatDateTime,
    formatMoney,
    formatQuantity,
} from '@/lib/format';
import { soldBatchText } from '@/lib/batches';
import type { SoldBatch } from '@/lib/batches';
import { whatsappLink } from '@/lib/sale';
import { create as newBill } from '@/routes/billing';
import { send as sendEinvoiceRoute } from '@/routes/einvoices';
import { index as receiptsIndex } from '@/routes/receipts';
import { documentLabel } from '@/lib/documents';
import { show as showDocument } from '@/routes/documents';
import { cancel, index, returnMethod } from '@/routes/sales';

type Item = {
    id: string;
    line_no: number;
    name: string;
    name_ta: string | null;
    qty: string;
    /** "2 strip + 6 pcs", and the same for what came back (decision #111). */
    qty_label?: string;
    returned_label?: string;
    rate: string;
    /** The pack the rate is for ("strip"). */
    rate_unit?: string | null;
    mrp: string | null;
    discount_pct: string;
    discount_amount: string;
    bill_discount_share: string;
    gst_rate: string;
    taxable_amount: string;
    tax_amount: string;
    line_total: string;
    unit: string | null;
    decimals: number;
    returned_qty: string;
    batches: SoldBatch[];
};

const props = defineProps<{
    sale: {
        id: string;
        number: string;
        status: 'completed' | 'cancelled';
        counter_code: string;
        mode: string;
        office: boolean;
        due_date: string | null;
        source_document: {
            id: string;
            kind: 'quotation' | 'order' | 'challan';
            number: string;
        } | null;
        customer_name: string | null;
        customer_phone: string | null;
        customer_gstin: string | null;
        customer_drug_licence_no: string | null;
        price_list_name: string | null;
        is_tax_invoice: boolean;
        is_interstate: boolean;
        item_count: number;
        gross_amount: string;
        line_discount: string;
        bill_discount: string;
        taxable_amount: string;
        cgst_amount: string;
        sgst_amount: string;
        igst_amount: string;
        round_off: string;
        grand_total: string;
        paid_amount: string;
        tendered_amount: string;
        change_returned: string;
        refunded_amount: string;
        balance_due: string;
        returned_amount: string;
        returns: {
            id: string;
            number: string;
            return_date: string;
            item_count: number;
            grand_total: string;
            due_reduced: string;
            refund_amount: string;
            refund_method: string | null;
            reason: string | null;
            print_url: string;
        }[];
        notes: string | null;
        cancel_reason: string | null;
        sold_at: string;
        cancelled_at: string | null;
        created_by: string | null;
        customer: {
            id: string;
            code: string;
            name: string;
            phone: string | null;
            due_amount: string;
        } | null;
        items: Item[];
        payments: {
            id: string;
            amount: string;
            paid_on: string;
            method: string;
            reference: string | null;
            via_receipt: boolean;
        }[];
        print_url: string;
        credit_note_number: string | null;
        einvoices: {
            id: string;
            for_return: boolean;
            doc_type: 'INV' | 'CRN';
            doc_number: string;
            status: 'pending' | 'generated' | 'failed' | 'cancelled';
            practice: boolean;
            irn: string | null;
            ack_no: string | null;
            ack_at: string | null;
            error: string | null;
            cancel_until: string | null;
        }[];
        credit_note_url: string | null;
        share_url: string;
    };
    canCancel: boolean;
    canSendEinvoice: boolean;
}>();

const { t, locale } = useTrans();
const money = (v: string | number) => formatMoney(v, locale.value);
const qty = (v: string, d: number) =>
    formatQuantity(v, Number(v) % 1 === 0 ? 0 : Math.max(d, 1));

watch(
    () => props.sale.number,
    () =>
        setLayoutProps({
            breadcrumbs: [
                { title: 'Bills', href: index() },
                { title: props.sale.number, href: index() },
            ],
        }),
    { immediate: true },
);

const today = new Date().toLocaleDateString('en-CA');
const hasReturns = computed(() => props.sale.returns.length > 0);
const canReturn = computed(
    () =>
        props.canCancel &&
        props.sale.status === 'completed' &&
        props.sale.items.some((i) => Number(i.returned_qty) < Number(i.qty)),
);
const confirming = ref(false);
const reason = ref('');
const cancelError = ref<string | undefined>();

function cancelSale(): void {
    cancelError.value = undefined;
    router.post(
        cancel(props.sale.id),
        { reason: reason.value || null },
        {
            preserveScroll: true,
            onSuccess: () => (confirming.value = false),
            onError: (e) => (cancelError.value = e.sale ?? e.reason),
        },
    );
}

function sendEinvoice(id: string): void {
    router.post(sendEinvoiceRoute(id).url, {}, { preserveScroll: true });
}

function print(paper?: 'a4'): void {
    const url = paper
        ? `${props.sale.print_url}?paper=a4`
        : props.sale.print_url;
    window.open(url, '_blank', 'noopener,width=480,height=680');
}

const shareText = () =>
    t('Your bill :number: :amount. View: :url', {
        number: props.sale.number,
        amount: money(props.sale.grand_total),
        url: props.sale.share_url,
    });
</script>

<template>
    <Head :title="sale.number" />

    <div class="mx-auto flex w-full max-w-5xl flex-col gap-5 p-4 md:p-6">
        <header class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex items-center gap-3">
                <Button variant="ghost" size="icon" as-child
                    ><Link :href="index()" :aria-label="t('Back')"
                        ><ArrowLeft class="size-4" /></Link
                ></Button>
                <div>
                    <h1
                        class="flex flex-wrap items-center gap-2 text-2xl font-extrabold tracking-tight"
                    >
                        <span class="font-mono">{{ sale.number }}</span>
                        <span
                            class="rounded-full px-2 py-0.5 text-xs font-semibold"
                            :class="
                                sale.status === 'completed'
                                    ? 'bg-primary/10 text-primary'
                                    : 'bg-destructive/10 text-destructive'
                            "
                            >{{
                                sale.status === 'completed'
                                    ? t('Completed')
                                    : t('Cancelled')
                            }}</span
                        >
                    </h1>
                    <p class="text-sm text-muted-foreground">
                        {{ formatDateTime(sale.sold_at, locale) }} ·
                        <template v-if="sale.office"
                            >{{ t('Office invoice') }} ·</template
                        >
                        <template v-else
                            >{{ t('Counter') }}
                            {{ sale.counter_code }} ·</template
                        >
                        {{ sale.created_by ?? '—' }} ·
                        {{
                            sale.is_tax_invoice
                                ? t('Tax invoice')
                                : t('Bill of supply')
                        }}
                    </p>
                    <p
                        v-if="sale.source_document"
                        class="text-sm text-muted-foreground"
                    >
                        {{ t('Made from') }}
                        <Link
                            :href="showDocument(sale.source_document.id)"
                            class="font-mono font-semibold text-primary hover:underline"
                            >{{ sale.source_document.number }}</Link
                        >
                        ({{ t(documentLabel(sale.source_document.kind)) }})
                    </p>
                </div>
            </div>
            <div class="flex flex-wrap gap-2">
                <Button variant="outline" data-test="print" @click="print()"
                    ><Printer class="size-4" />{{ t('Print') }}</Button
                >
                <Button variant="outline" @click="print('a4')">A4</Button>
                <Button variant="outline" as-child
                    ><a
                        :href="whatsappLink(sale.customer_phone, shareText())"
                        target="_blank"
                        rel="noopener"
                        ><MessageCircle class="size-4" />WhatsApp</a
                    ></Button
                >
                <Button
                    v-if="canReturn"
                    variant="outline"
                    as-child
                    data-test="return-items"
                    ><Link :href="returnMethod(sale.id)"
                        ><Undo2 class="size-4" />{{ t('Return items') }}</Link
                    ></Button
                >
                <Button
                    v-if="
                        canCancel && sale.status === 'completed' && !hasReturns
                    "
                    variant="outline"
                    class="text-destructive"
                    data-test="cancel-bill"
                    @click="confirming = true"
                    ><Ban class="size-4" />{{ t('Cancel bill') }}</Button
                >
                <Button as-child
                    ><Link :href="newBill()"
                        ><Plus class="size-4" />{{ t('New bill') }}</Link
                    ></Button
                >
            </div>
        </header>

        <p
            v-if="sale.status === 'cancelled'"
            class="rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-3 text-sm text-destructive"
        >
            {{
                t('Cancelled on :date. Its stock was put back.', {
                    date: formatDateTime(sale.cancelled_at, locale),
                })
            }}
            <template v-if="Number(sale.refunded_amount) > 0">
                {{
                    t(':amount to give back to the customer.', {
                        amount: money(sale.refunded_amount),
                    })
                }}
            </template>
            <template v-if="sale.cancel_reason">
                — {{ sale.cancel_reason }}</template
            >
            <template v-if="sale.credit_note_number && sale.credit_note_url">
                <br />
                {{
                    t(
                        'Credit note :number was made because the bill is from an earlier month.',
                        { number: sale.credit_note_number },
                    )
                }}
                <a
                    :href="sale.credit_note_url"
                    target="_blank"
                    rel="noopener"
                    class="font-medium underline"
                    data-test="credit-note-link"
                    >{{ t('Print credit note') }}</a
                >
            </template>
        </p>

        <section
            v-for="e in sale.einvoices"
            :key="e.id"
            class="rounded-xl border bg-card p-4 text-sm shadow-xs"
            data-test="einvoice-panel"
        >
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="font-bold">
                    {{
                        t(
                            e.doc_type === 'CRN'
                                ? 'E-invoice of credit note :number'
                                : 'E-invoice',
                            { number: e.doc_number },
                        )
                    }}
                    <span
                        class="ml-2 rounded-full px-2 py-0.5 text-xs"
                        :class="{
                            'bg-emerald-500/15 text-emerald-700 dark:text-emerald-400':
                                e.status === 'generated',
                            'bg-amber-500/15 text-amber-700 dark:text-amber-400':
                                e.status === 'pending',
                            'bg-destructive/10 text-destructive':
                                e.status === 'failed',
                            'bg-muted text-muted-foreground':
                                e.status === 'cancelled',
                        }"
                        data-test="einvoice-status"
                        >{{
                            t(
                                {
                                    generated: 'Registered',
                                    pending: 'Waiting to send',
                                    failed: 'Not registered',
                                    cancelled: 'Cancelled',
                                }[e.status],
                            )
                        }}</span
                    >
                    <span
                        v-if="e.practice && e.irn"
                        class="ml-1 text-xs font-semibold text-amber-700 dark:text-amber-400"
                        >{{ t('practice') }}</span
                    >
                </h2>
                <Button
                    v-if="
                        canSendEinvoice &&
                        (e.status === 'failed' || e.status === 'pending')
                    "
                    size="sm"
                    data-test="einvoice-send"
                    @click="sendEinvoice(e.id)"
                    >{{ t('Send again') }}</Button
                >
            </div>
            <p v-if="e.irn" class="mt-2 font-mono text-xs break-all">
                IRN {{ e.irn }}
            </p>
            <p v-if="e.ack_no" class="text-xs text-muted-foreground">
                {{ t('Ack no') }} {{ e.ack_no }} ·
                {{ formatDateTime(e.ack_at, locale) }}
                <template v-if="e.cancel_until">
                    ·
                    {{
                        t('Can be cancelled until the end of :date.', {
                            date: formatDate(e.cancel_until, locale),
                        })
                    }}
                </template>
            </p>
            <p v-if="e.error" class="mt-2 text-destructive">
                {{ e.error }}
            </p>
        </section>

        <div class="overflow-x-auto rounded-xl border bg-card shadow-xs">
            <table class="w-full min-w-[640px] text-sm">
                <thead
                    class="bg-muted/60 text-left text-xs tracking-wide text-muted-foreground uppercase"
                >
                    <tr>
                        <th class="px-4 py-3">#</th>
                        <th class="px-4 py-3">{{ t('Item') }}</th>
                        <th class="px-4 py-3 text-right">{{ t('Qty') }}</th>
                        <th class="px-4 py-3 text-right">{{ t('Rate') }}</th>
                        <th class="px-4 py-3 text-right">
                            {{ t('Discount') }}
                        </th>
                        <th
                            v-if="sale.is_tax_invoice"
                            class="px-4 py-3 text-right"
                        >
                            GST
                        </th>
                        <th class="px-4 py-3 text-right">{{ t('Amount') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <tr v-for="item in sale.items" :key="item.id">
                        <td class="px-4 py-2.5 text-muted-foreground">
                            {{ item.line_no }}
                        </td>
                        <td class="px-4 py-2.5 font-semibold">
                            {{
                                locale === 'ta' && item.name_ta
                                    ? item.name_ta
                                    : item.name
                            }}
                            <span
                                v-if="item.batches.length"
                                class="block text-xs font-normal text-muted-foreground"
                                >{{ soldBatchText(item.batches, t) }}</span
                            >
                        </td>
                        <td class="px-4 py-2.5 text-right tabular-nums">
                            {{
                                item.qty_label ??
                                `${qty(item.qty, item.decimals)} ${item.unit ?? ''}`
                            }}
                            <span
                                v-if="Number(item.returned_qty) > 0"
                                class="block text-xs text-saffron"
                                >{{
                                    t(':qty returned', {
                                        qty:
                                            item.returned_label ??
                                            qty(
                                                item.returned_qty,
                                                item.decimals,
                                            ),
                                    })
                                }}</span
                            >
                        </td>
                        <td class="px-4 py-2.5 text-right tabular-nums">
                            {{ money(item.rate) }}
                            <span
                                v-if="item.rate_unit"
                                class="block text-xs text-muted-foreground"
                                >/ {{ item.rate_unit }}</span
                            >
                        </td>
                        <td
                            class="px-4 py-2.5 text-right text-muted-foreground tabular-nums"
                        >
                            {{
                                Number(item.discount_amount) +
                                    Number(item.bill_discount_share) >
                                0
                                    ? money(
                                          Number(item.discount_amount) +
                                              Number(item.bill_discount_share),
                                      )
                                    : '—'
                            }}
                        </td>
                        <td
                            v-if="sale.is_tax_invoice"
                            class="px-4 py-2.5 text-right tabular-nums"
                        >
                            {{ Number(item.gst_rate) }}%
                            <span class="block text-xs text-muted-foreground">{{
                                money(item.tax_amount)
                            }}</span>
                        </td>
                        <td
                            class="px-4 py-2.5 text-right font-semibold tabular-nums"
                        >
                            {{ money(item.line_total) }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <section
            v-if="hasReturns"
            class="rounded-xl border bg-card p-4 shadow-xs"
            data-test="returns"
        >
            <h2 class="mb-2 flex items-center gap-2 font-bold">
                <Undo2 class="size-4 text-saffron" />{{ t('Returns') }}
            </h2>
            <ul class="divide-y text-sm">
                <li
                    v-for="r in sale.returns"
                    :key="r.id"
                    class="flex flex-wrap items-center justify-between gap-2 py-2"
                >
                    <span>
                        <span class="font-mono font-semibold">{{
                            r.number
                        }}</span>
                        · {{ formatDate(r.return_date, locale) }} ·
                        {{
                            r.item_count === 1
                                ? t('1 item')
                                : t(':count items', { count: r.item_count })
                        }}
                        <span
                            v-if="Number(r.due_reduced) > 0"
                            class="block text-xs text-muted-foreground"
                            >{{
                                t(':amount taken off the amount due', {
                                    amount: money(r.due_reduced),
                                })
                            }}</span
                        >
                        <span
                            v-if="Number(r.refund_amount) > 0"
                            class="block text-xs text-muted-foreground"
                            >{{
                                t(':amount paid back (:method)', {
                                    amount: money(r.refund_amount),
                                    method: r.refund_method ?? '—',
                                })
                            }}</span
                        >
                        <span
                            v-if="r.reason"
                            class="block text-xs text-muted-foreground"
                            >{{ r.reason }}</span
                        >
                    </span>
                    <span class="flex items-center gap-3">
                        <a
                            :href="r.print_url"
                            target="_blank"
                            rel="noopener"
                            class="text-sm font-semibold text-primary hover:underline"
                            >{{ t('Print credit note') }}</a
                        >
                        <span class="font-semibold tabular-nums"
                            >− {{ money(r.grand_total) }}</span
                        >
                    </span>
                </li>
            </ul>
        </section>

        <div class="grid gap-4 md:grid-cols-2">
            <section
                class="flex flex-col gap-3 rounded-xl border bg-card p-4 shadow-xs"
            >
                <h2 class="flex items-center gap-2 font-bold">
                    <HandCoins class="size-4 text-primary" />{{ t('Payments') }}
                </h2>
                <p class="text-sm">
                    <span class="text-muted-foreground"
                        >{{ t('Customer') }}:&nbsp;</span
                    >
                    <span class="font-semibold">
                        {{
                            sale.customer?.name ??
                            sale.customer_name ??
                            t('Walk-in')
                        }}</span
                    >
                    <template v-if="sale.customer_phone">
                        · {{ sale.customer_phone }}</template
                    >
                    <template v-if="sale.customer_gstin">
                        · GSTIN {{ sale.customer_gstin }}</template
                    >
                    <template v-if="sale.customer_drug_licence_no">
                        · {{ t('Drug licence no.') }}
                        {{ sale.customer_drug_licence_no }}</template
                    >
                    <template v-if="sale.price_list_name">
                        ·
                        {{
                            t(':list prices', { list: sale.price_list_name })
                        }}</template
                    >
                </p>
                <ul v-if="sale.payments.length" class="divide-y text-sm">
                    <li
                        v-for="p in sale.payments"
                        :key="p.id"
                        class="flex justify-between py-2"
                    >
                        <span>
                            {{ formatDate(p.paid_on, locale) }} · {{ p.method }}
                            <span
                                v-if="p.reference"
                                class="text-muted-foreground"
                                >({{ p.reference }})</span
                            >
                            <span
                                v-if="p.via_receipt"
                                class="text-xs text-primary"
                            >
                                · {{ t('received later') }}</span
                            >
                        </span>
                        <span class="font-semibold tabular-nums">{{
                            money(p.amount)
                        }}</span>
                    </li>
                </ul>
                <p v-else class="text-sm text-muted-foreground">
                    {{ t('Nothing paid yet.') }}
                </p>
                <p
                    v-if="Number(sale.change_returned) > 0"
                    class="text-xs text-muted-foreground"
                >
                    {{
                        t('Received :tendered, gave back :change.', {
                            tendered: money(sale.tendered_amount),
                            change: money(sale.change_returned),
                        })
                    }}
                </p>
                <div
                    class="mt-auto flex items-baseline justify-between border-t pt-3"
                >
                    <span class="font-semibold">{{ t('Balance due') }}</span>
                    <span class="flex items-center gap-3">
                        <Link
                            v-if="Number(sale.balance_due) > 0 && sale.customer"
                            :href="
                                receiptsIndex({
                                    query: { customer: sale.customer.id },
                                })
                            "
                            class="text-sm font-semibold text-primary hover:underline"
                            >{{ t('Receive') }}</Link
                        >
                        <span
                            class="text-xl font-extrabold tabular-nums"
                            :class="
                                sale.status === 'cancelled'
                                    ? 'text-muted-foreground'
                                    : Number(sale.balance_due) > 0
                                      ? 'text-saffron'
                                      : 'text-primary'
                            "
                            >{{
                                sale.status === 'cancelled'
                                    ? t('Cancelled')
                                    : Number(sale.balance_due) > 0
                                      ? money(sale.balance_due)
                                      : t('Fully paid')
                            }}</span
                        >
                    </span>
                </div>
                <p
                    v-if="
                        sale.status === 'completed' &&
                        Number(sale.balance_due) > 0 &&
                        sale.due_date
                    "
                    class="text-right text-sm"
                    :class="
                        sale.due_date < today
                            ? 'font-semibold text-destructive'
                            : 'text-muted-foreground'
                    "
                    data-test="due-date"
                >
                    {{
                        sale.due_date < today
                            ? t('Overdue since :date', {
                                  date: formatDate(sale.due_date, locale),
                              })
                            : t('To be paid by :date', {
                                  date: formatDate(sale.due_date, locale),
                              })
                    }}
                </p>
            </section>

            <dl
                class="grid content-start gap-2 rounded-xl border bg-card p-4 text-sm shadow-xs"
            >
                <div class="flex justify-between">
                    <dt class="text-muted-foreground">
                        {{ t('Items value') }}
                    </dt>
                    <dd class="tabular-nums">{{ money(sale.gross_amount) }}</dd>
                </div>
                <div
                    v-if="Number(sale.line_discount)"
                    class="flex justify-between"
                >
                    <dt class="text-muted-foreground">
                        {{ t('Item discounts') }}
                    </dt>
                    <dd class="tabular-nums">
                        − {{ money(sale.line_discount) }}
                    </dd>
                </div>
                <div
                    v-if="Number(sale.bill_discount)"
                    class="flex justify-between"
                >
                    <dt class="text-muted-foreground">
                        {{ t('Bill discount') }}
                    </dt>
                    <dd class="tabular-nums">
                        − {{ money(sale.bill_discount) }}
                    </dd>
                </div>
                <template v-if="sale.is_tax_invoice">
                    <div class="flex justify-between">
                        <dt class="text-muted-foreground">
                            {{ t('Taxable value') }}
                        </dt>
                        <dd class="tabular-nums">
                            {{ money(sale.taxable_amount) }}
                        </dd>
                    </div>
                    <div v-if="sale.is_interstate" class="flex justify-between">
                        <dt class="text-muted-foreground">IGST</dt>
                        <dd class="tabular-nums">
                            {{ money(sale.igst_amount) }}
                        </dd>
                    </div>
                    <template v-else>
                        <div class="flex justify-between">
                            <dt class="text-muted-foreground">CGST</dt>
                            <dd class="tabular-nums">
                                {{ money(sale.cgst_amount) }}
                            </dd>
                        </div>
                        <div class="flex justify-between">
                            <dt class="text-muted-foreground">SGST</dt>
                            <dd class="tabular-nums">
                                {{ money(sale.sgst_amount) }}
                            </dd>
                        </div>
                    </template>
                </template>
                <div v-if="Number(sale.round_off)" class="flex justify-between">
                    <dt class="text-muted-foreground">{{ t('Round off') }}</dt>
                    <dd class="tabular-nums">{{ money(sale.round_off) }}</dd>
                </div>
                <div
                    class="mt-1 flex items-baseline justify-between border-t pt-3"
                >
                    <dt class="font-bold">{{ t('Bill total') }}</dt>
                    <dd class="text-2xl font-extrabold tabular-nums">
                        {{ money(sale.grand_total) }}
                    </dd>
                </div>
                <div
                    v-if="Number(sale.returned_amount) > 0"
                    class="flex justify-between"
                    data-test="returned-amount"
                >
                    <dt class="text-muted-foreground">{{ t('Returned') }}</dt>
                    <dd class="font-semibold text-saffron tabular-nums">
                        − {{ money(sale.returned_amount) }}
                    </dd>
                </div>
                <p v-if="sale.notes" class="text-xs text-muted-foreground">
                    {{ sale.notes }}
                </p>
            </dl>
        </div>
    </div>

    <Dialog v-model:open="confirming">
        <DialogContent class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle>{{
                    t('Cancel :number?', { number: sale.number })
                }}</DialogTitle>
                <DialogDescription>
                    {{
                        t(
                            'Its items go back into stock and any credit is removed from the customer. The bill number stays used.',
                        )
                    }}
                </DialogDescription>
            </DialogHeader>
            <Input
                v-model="reason"
                maxlength="200"
                :placeholder="t('Reason (optional)')"
            />
            <InputError :message="cancelError" />
            <DialogFooter class="gap-2">
                <Button variant="outline" @click="confirming = false">{{
                    t('Keep it')
                }}</Button>
                <Button
                    variant="destructive"
                    data-test="confirm-cancel"
                    @click="cancelSale"
                    >{{ t('Cancel bill') }}</Button
                >
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
