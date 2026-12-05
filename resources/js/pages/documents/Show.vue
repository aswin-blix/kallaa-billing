<script setup lang="ts">
import { Head, Link, router, setLayoutProps } from '@inertiajs/vue3';
import {
    ArrowLeft,
    ArrowRight,
    Ban,
    MessageCircle,
    Pencil,
    Printer,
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
    documentLabel,
    documentPlural,
    makeLabel,
    statusLabel,
} from '@/lib/documents';
import type { DocumentKind, DocumentStatus, FormKind } from '@/lib/documents';
import {
    formatDate,
    formatDateTime,
    formatMoney,
    formatQuantity,
} from '@/lib/format';
import { soldBatchText } from '@/lib/batches';
import type { SoldBatch } from '@/lib/batches';
import { whatsappLink } from '@/lib/sale';
import { cancel, create, edit, index, show } from '@/routes/documents';
import { create as newInvoice } from '@/routes/invoices';
import { show as showSale } from '@/routes/sales';

type Item = {
    id: string;
    line_no: number;
    name: string;
    name_ta: string | null;
    hsn: string | null;
    qty: string;
    /** "2 strip + 6 pcs" (decision #111). */
    qty_label?: string;
    rate: string;
    /** The pack the rate is for ("strip"). */
    rate_unit?: string | null;
    discount_pct: string;
    discount_amount: string;
    gst_rate: string;
    taxable_amount: string;
    tax_amount: string;
    line_total: string;
    unit: string | null;
    decimals: number;
    batches: SoldBatch[];
};

const props = defineProps<{
    document: {
        id: string;
        kind: DocumentKind;
        number: string;
        status: DocumentStatus;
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
        notes: string | null;
        cancel_reason: string | null;
        doc_date: string;
        valid_until: string | null;
        created_at: string;
        cancelled_at: string | null;
        created_by: string | null;
        source: { id: string; kind: DocumentKind; number: string } | null;
        next_document: {
            id: string;
            kind: DocumentKind;
            number: string;
            status: DocumentStatus;
        } | null;
        sale: { id: string; number: string; status: string } | null;
        editable: boolean;
        next: FormKind[];
        items: Item[];
        print_url: string;
    };
}>();

const { t, locale } = useTrans();
const money = (v: string | number) => formatMoney(v, locale.value);
const today = new Date().toLocaleDateString('en-CA');
const doc = computed(() => props.document);

watch(
    () => props.document.id,
    () =>
        setLayoutProps({
            breadcrumbs: [
                {
                    title: documentPlural(props.document.kind),
                    href: index({ query: { kind: props.document.kind } }),
                },
                { title: props.document.number, href: show(props.document.id) },
            ],
        }),
    { immediate: true },
);

const status = computed(() =>
    statusLabel(doc.value.status, doc.value.valid_until, today),
);

function makeHref(kind: FormKind) {
    return kind === 'invoice'
        ? newInvoice({ query: { from: doc.value.id } })
        : create({ query: { kind, from: doc.value.id } });
}

function print(): void {
    window.open(doc.value.print_url, '_blank', 'noopener');
}

const shareText = () =>
    `${t(documentLabel(doc.value.kind))} ${doc.value.number}\n` +
    doc.value.items
        .map(
            (i) =>
                `${i.name} × ${formatQuantity(i.qty, i.decimals)} = ${money(i.line_total)}`,
        )
        .join('\n') +
    `\n${t('Total')}: ${money(doc.value.grand_total)}` +
    (doc.value.valid_until
        ? `\n${t('Offer valid until')} ${formatDate(doc.value.valid_until, locale.value)}`
        : '');

const confirming = ref(false);
const reason = ref('');
const cancelError = ref<string | undefined>();
function doCancel(): void {
    router.post(
        cancel(doc.value.id).url,
        { reason: reason.value || null },
        {
            preserveScroll: true,
            onSuccess: () => (confirming.value = false),
            onError: (errors) =>
                (cancelError.value = errors.document ?? errors.reason),
        },
    );
}
</script>

<template>
    <Head :title="doc.number" />

    <div class="mx-auto flex w-full max-w-5xl flex-col gap-5 p-4 md:p-6">
        <header class="flex flex-wrap items-start justify-between gap-3">
            <div class="flex items-start gap-3">
                <Button variant="ghost" size="icon" as-child
                    ><Link
                        :href="index({ query: { kind: doc.kind } })"
                        :aria-label="t('Back')"
                        ><ArrowLeft class="size-4" /></Link
                ></Button>
                <div>
                    <p
                        class="text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                    >
                        {{ t(documentLabel(doc.kind)) }}
                    </p>
                    <h1
                        class="flex flex-wrap items-center gap-2 text-2xl font-extrabold tracking-tight"
                    >
                        <span class="font-mono">{{ doc.number }}</span>
                        <span
                            class="rounded-full px-2 py-0.5 text-xs font-semibold"
                            :class="{
                                'bg-primary/10 text-primary': status === 'Open',
                                'bg-destructive/10 text-destructive':
                                    status === 'Cancelled',
                                'bg-saffron/15 text-saffron':
                                    status === 'Expired',
                                'bg-muted text-muted-foreground':
                                    status === 'Done',
                            }"
                            data-test="status"
                            >{{ t(status) }}</span
                        >
                    </h1>
                    <p class="text-sm text-muted-foreground">
                        {{ formatDate(doc.doc_date, locale) }} ·
                        {{ doc.created_by ?? '—' }}
                        <template v-if="doc.valid_until">
                            · {{ t('Offer valid until') }}
                            {{ formatDate(doc.valid_until, locale) }}</template
                        >
                    </p>
                </div>
            </div>
            <div class="flex flex-wrap gap-2">
                <Button variant="outline" @click="print"
                    ><Printer class="size-4" />{{ t('Print / PDF') }}</Button
                >
                <Button variant="outline" as-child
                    ><a
                        :href="whatsappLink(doc.customer_phone, shareText())"
                        target="_blank"
                        rel="noopener"
                        ><MessageCircle class="size-4" />WhatsApp</a
                    ></Button
                >
                <Button v-if="doc.editable" variant="outline" as-child
                    ><Link :href="edit(doc.id)" data-test="edit-document"
                        ><Pencil class="size-4" />{{ t('Change') }}</Link
                    ></Button
                >
                <Button
                    v-if="doc.status === 'open'"
                    variant="outline"
                    class="text-destructive"
                    data-test="cancel-document"
                    @click="confirming = true"
                    ><Ban class="size-4" />{{ t('Cancel') }}</Button
                >
            </div>
        </header>

        <!-- Next step -->
        <section
            v-if="doc.next.length"
            class="flex flex-wrap items-center gap-2 rounded-xl border border-primary/30 bg-primary/5 p-4"
        >
            <p class="mr-auto text-sm font-semibold">
                {{
                    doc.kind === 'challan'
                        ? t('Goods have left. Make the bill when ready.')
                        : t('Next step')
                }}
            </p>
            <Button
                v-for="(k, i) in doc.next"
                :key="k"
                :variant="i === doc.next.length - 1 ? 'default' : 'outline'"
                as-child
                ><Link :href="makeHref(k)" :data-test="`make-${k}`"
                    >{{ t(makeLabel(k)) }}<ArrowRight class="size-4" /></Link
            ></Button>
        </section>

        <section
            v-if="doc.source || doc.next_document || doc.sale"
            class="grid gap-1 rounded-xl border bg-card p-4 text-sm shadow-xs"
        >
            <p v-if="doc.source">
                {{ t('Made from') }}
                <Link
                    :href="show(doc.source.id)"
                    class="font-mono font-semibold text-primary hover:underline"
                    >{{ doc.source.number }}</Link
                >
                ({{ t(documentLabel(doc.source.kind)) }})
            </p>
            <p v-if="doc.next_document">
                {{ t('Turned into') }}
                <Link
                    :href="show(doc.next_document.id)"
                    class="font-mono font-semibold text-primary hover:underline"
                    >{{ doc.next_document.number }}</Link
                >
                ({{ t(documentLabel(doc.next_document.kind)) }})
            </p>
            <p v-if="doc.sale" data-test="made-bill">
                {{ t('Billed as') }}
                <Link
                    :href="showSale(doc.sale.id)"
                    class="font-mono font-semibold text-primary hover:underline"
                    >{{ doc.sale.number }}</Link
                >
            </p>
        </section>

        <p
            v-if="doc.status === 'cancelled'"
            class="rounded-xl border border-destructive/30 bg-destructive/5 p-4 text-sm"
        >
            {{ t('Cancelled') }}
            <template v-if="doc.cancelled_at">{{
                formatDateTime(doc.cancelled_at, locale)
            }}</template>
            <template v-if="doc.cancel_reason">
                · {{ doc.cancel_reason }}</template
            >
            <template v-if="doc.kind === 'challan'">
                · {{ t('Stock put back.') }}</template
            >
        </p>

        <section class="grid gap-4 md:grid-cols-3">
            <div class="rounded-xl border bg-card p-4 text-sm shadow-xs">
                <p class="text-xs text-muted-foreground uppercase">
                    {{
                        doc.kind === 'challan'
                            ? t('Delivered to')
                            : t('Customer')
                    }}
                </p>
                <p class="font-semibold">{{ doc.customer_name ?? '—' }}</p>
                <p v-if="doc.customer_phone" class="text-muted-foreground">
                    {{ doc.customer_phone }}
                </p>
                <p v-if="doc.customer_gstin" class="text-muted-foreground">
                    GSTIN {{ doc.customer_gstin }}
                </p>
                <p
                    v-if="doc.customer_drug_licence_no"
                    class="text-muted-foreground"
                >
                    {{ t('Drug licence no.') }}
                    {{ doc.customer_drug_licence_no }}
                </p>
                <p
                    v-if="doc.price_list_name"
                    class="mt-1 text-xs font-semibold text-saffron"
                >
                    {{ t(':list prices', { list: doc.price_list_name }) }}
                </p>
            </div>
            <dl
                class="grid content-start gap-1.5 rounded-xl border bg-card p-4 text-sm shadow-xs md:col-span-2"
            >
                <div class="flex justify-between">
                    <dt class="text-muted-foreground">
                        {{ t('Items value') }}
                    </dt>
                    <dd class="tabular-nums">{{ money(doc.gross_amount) }}</dd>
                </div>
                <div
                    v-if="
                        Number(doc.line_discount) + Number(doc.bill_discount) >
                        0
                    "
                    class="flex justify-between"
                >
                    <dt class="text-muted-foreground">{{ t('Discount') }}</dt>
                    <dd class="tabular-nums">
                        −
                        {{
                            money(
                                Number(doc.line_discount) +
                                    Number(doc.bill_discount),
                            )
                        }}
                    </dd>
                </div>
                <template v-if="doc.is_tax_invoice">
                    <div class="flex justify-between">
                        <dt class="text-muted-foreground">
                            {{ t('Taxable value') }}
                        </dt>
                        <dd class="tabular-nums">
                            {{ money(doc.taxable_amount) }}
                        </dd>
                    </div>
                    <div v-if="doc.is_interstate" class="flex justify-between">
                        <dt class="text-muted-foreground">IGST</dt>
                        <dd class="tabular-nums">
                            {{ money(doc.igst_amount) }}
                        </dd>
                    </div>
                    <div v-else class="flex justify-between">
                        <dt class="text-muted-foreground">CGST + SGST</dt>
                        <dd class="tabular-nums">
                            {{ money(doc.cgst_amount) }} +
                            {{ money(doc.sgst_amount) }}
                        </dd>
                    </div>
                </template>
                <div class="flex items-baseline justify-between border-t pt-2">
                    <dt class="font-bold">{{ t('Total') }}</dt>
                    <dd
                        class="text-xl font-extrabold tabular-nums"
                        data-test="grand-total"
                    >
                        {{ money(doc.grand_total) }}
                    </dd>
                </div>
            </dl>
        </section>

        <div class="overflow-x-auto rounded-xl border bg-card shadow-xs">
            <table class="w-full min-w-[560px] text-sm">
                <thead
                    class="border-b text-left text-xs tracking-wide text-muted-foreground uppercase"
                >
                    <tr>
                        <th class="px-4 py-2.5">#</th>
                        <th class="px-4 py-2.5">{{ t('Item') }}</th>
                        <th class="px-4 py-2.5 text-right">{{ t('Qty') }}</th>
                        <th class="px-4 py-2.5 text-right">{{ t('Rate') }}</th>
                        <th class="px-4 py-2.5 text-right">
                            {{ t('Amount') }}
                        </th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <tr v-for="i in doc.items" :key="i.id">
                        <td class="px-4 py-2.5 text-muted-foreground">
                            {{ i.line_no }}
                        </td>
                        <td class="px-4 py-2.5">
                            <p class="font-semibold">
                                {{
                                    locale === 'ta' && i.name_ta
                                        ? i.name_ta
                                        : i.name
                                }}
                            </p>
                            <p
                                v-if="i.batches.length"
                                class="text-xs text-muted-foreground"
                            >
                                {{ soldBatchText(i.batches, t) }}
                            </p>
                            <p
                                v-if="Number(i.discount_amount) > 0"
                                class="text-xs text-muted-foreground"
                            >
                                {{ t('Disc %') }} {{ Number(i.discount_pct) }} ·
                                −{{ money(i.discount_amount) }}
                            </p>
                        </td>
                        <td class="px-4 py-2.5 text-right tabular-nums">
                            {{
                                i.qty_label ??
                                `${formatQuantity(i.qty, i.decimals)} ${i.unit ?? ''}`
                            }}
                        </td>
                        <td class="px-4 py-2.5 text-right tabular-nums">
                            {{ money(i.rate) }}
                            <span
                                v-if="i.rate_unit"
                                class="block text-xs text-muted-foreground"
                                >/ {{ i.rate_unit }}</span
                            >
                        </td>
                        <td
                            class="px-4 py-2.5 text-right font-semibold tabular-nums"
                        >
                            {{ money(i.line_total) }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <p
            v-if="doc.notes"
            class="rounded-xl border bg-card p-4 text-sm shadow-xs"
        >
            <span class="font-semibold">{{ t('Notes') }}:</span> {{ doc.notes }}
        </p>
    </div>

    <Dialog v-model:open="confirming">
        <DialogContent class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle>{{
                    t('Cancel :number?', { number: doc.number })
                }}</DialogTitle>
                <DialogDescription>
                    {{
                        doc.kind === 'challan'
                            ? t(
                                  'The goods come back into stock. Use this when they were returned or never sent.',
                              )
                            : t('It stays in the list, marked cancelled.')
                    }}
                </DialogDescription>
            </DialogHeader>
            <div class="grid gap-1.5">
                <Input
                    v-model="reason"
                    maxlength="200"
                    :placeholder="t('Reason (optional)')"
                />
                <InputError :message="cancelError" />
            </div>
            <DialogFooter class="gap-2">
                <Button variant="outline" @click="confirming = false">{{
                    t('Keep')
                }}</Button>
                <Button
                    variant="destructive"
                    data-test="confirm-cancel"
                    @click="doCancel"
                    >{{
                        t('Cancel :document', {
                            document: t(documentLabel(doc.kind)).toLowerCase(),
                        })
                    }}</Button
                >
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
