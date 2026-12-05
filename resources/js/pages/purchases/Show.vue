<script setup lang="ts">
import { Head, Link, router, setLayoutProps, useForm } from '@inertiajs/vue3';
import { ArrowLeft, Ban, HandCoins, Plus, Undo2 } from '@lucide/vue';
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
import { Label } from '@/components/ui/label';
import { useTrans } from '@/composables/useTrans';
import {
    formatDate,
    formatDateTime,
    formatMoney,
    formatQuantity,
} from '@/lib/format';
import { cancel, create, index, returnMethod } from '@/routes/purchases';
import { store as storePayment } from '@/routes/purchases/payments';
import { movements } from '@/routes/stock';

type Item = {
    id: string;
    line_no: number;
    qty: string;
    free_qty: string;
    /** "10 strip", and the same for free and sent back (decision #111). */
    qty_label?: string;
    free_label?: string;
    returned_label?: string;
    rate: string;
    /** The pack the rate is for ("strip"). */
    rate_unit?: string | null;
    discount_pct: string;
    gst_rate: string;
    taxable_amount: string;
    tax_amount: string;
    line_total: string;
    unit_cost: string;
    batch_no: string | null;
    expiry_date: string | null;
    mrp: string | null;
    selling_price: string | null;
    product: { id: string; code: string; name: string } | null;
    unit: string | null;
    returned_qty: string;
};

const props = defineProps<{
    purchase: {
        id: string;
        number: string;
        status: 'posted' | 'cancelled';
        purchase_date: string;
        supplier_invoice_no: string | null;
        supplier_invoice_date: string | null;
        is_interstate: boolean;
        prices_include_tax: boolean;
        gross_amount: string;
        discount_amount: string;
        taxable_amount: string;
        cgst_amount: string;
        sgst_amount: string;
        igst_amount: string;
        other_charges: string;
        round_off: string;
        grand_total: string;
        paid_amount: string;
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
        posted_at: string | null;
        cancelled_at: string | null;
        created_by: string | null;
        supplier: {
            id: string;
            code: string;
            name: string;
            phone: string | null;
            gstin: string | null;
            drug_licence_no: string | null;
            city: string | null;
        } | null;
        items: Item[];
        payments: {
            id: string;
            amount: string;
            paid_on: string;
            method: string | null;
            reference: string | null;
        }[];
    };
    paymentMethods: { id: string; name: string }[];
}>();

const { t, locale } = useTrans();
const money = (v: string | number) => formatMoney(v, locale.value);

watch(
    () => props.purchase.number,
    () =>
        setLayoutProps({
            breadcrumbs: [
                { title: 'Purchases', href: index() },
                { title: props.purchase.number, href: index() },
            ],
        }),
    { immediate: true },
);

const paying = ref(false);
const confirmingCancel = ref(false);
const cancelError = ref<string | undefined>();
const today = new Date().toLocaleDateString('en-CA');
const hasReturns = computed(() => props.purchase.returns.length > 0);
const canReturn = computed(
    () =>
        props.purchase.status === 'posted' &&
        props.purchase.items.some(
            (i) => Number(i.returned_qty) < Number(i.qty) + Number(i.free_qty),
        ),
);

const payment = useForm({
    amount: '',
    paid_on: today,
    payment_method_id: props.paymentMethods[0]?.id ?? '',
    reference: '',
});

function openPayment(): void {
    payment.reset();
    payment.amount = String(Number(props.purchase.balance_due));
    paying.value = true;
}

function savePayment(): void {
    payment.post(storePayment(props.purchase.id).url, {
        preserveScroll: true,
        onSuccess: () => (paying.value = false),
    });
}

function cancelPurchase(): void {
    cancelError.value = undefined;
    router.post(
        cancel(props.purchase.id),
        {},
        {
            preserveScroll: true,
            onSuccess: () => (confirmingCancel.value = false),
            onError: (e) => (cancelError.value = e.purchase),
        },
    );
}

const qty = (v: string) =>
    formatQuantity(v, v.includes('.') && !/\.0+$/.test(v) ? 3 : 0);
</script>

<template>
    <Head :title="purchase.number" />

    <div class="mx-auto flex w-full max-w-6xl flex-col gap-5 p-4 md:p-6">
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
                        <span class="font-mono">{{ purchase.number }}</span>
                        <span
                            class="rounded-full px-2 py-0.5 text-xs font-semibold"
                            :class="
                                purchase.status === 'posted'
                                    ? 'bg-primary/10 text-primary'
                                    : 'bg-destructive/10 text-destructive'
                            "
                            >{{
                                purchase.status === 'posted'
                                    ? t('Posted')
                                    : t('Cancelled')
                            }}</span
                        >
                    </h1>
                    <p class="text-sm text-muted-foreground">
                        {{ purchase.supplier?.name }} ·
                        {{ formatDate(purchase.purchase_date, locale) }}
                        <template v-if="purchase.supplier_invoice_no">
                            · {{ t('Bill') }} {{ purchase.supplier_invoice_no }}
                            <template v-if="purchase.supplier_invoice_date"
                                >({{
                                    formatDate(
                                        purchase.supplier_invoice_date,
                                        locale,
                                    )
                                }})</template
                            >
                        </template>
                        <template v-if="purchase.supplier?.drug_licence_no">
                            · {{ t('Drug licence no.') }}
                            {{ purchase.supplier.drug_licence_no }}</template
                        >
                    </p>
                </div>
            </div>
            <div class="flex flex-wrap gap-2">
                <Button
                    v-if="canReturn"
                    variant="outline"
                    as-child
                    data-test="return-items"
                    ><Link :href="returnMethod(purchase.id)"
                        ><Undo2 class="size-4" />{{
                            t('Return to supplier')
                        }}</Link
                    ></Button
                >
                <Button
                    v-if="purchase.status === 'posted' && !hasReturns"
                    variant="outline"
                    class="text-destructive"
                    @click="confirmingCancel = true"
                    ><Ban class="size-4" />{{ t('Cancel purchase') }}</Button
                >
                <Button as-child
                    ><Link :href="create()"
                        ><Plus class="size-4" />{{ t('New purchase') }}</Link
                    ></Button
                >
            </div>
        </header>

        <p
            v-if="purchase.status === 'cancelled'"
            class="rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-3 text-sm text-destructive"
        >
            {{
                t('Cancelled on :date. Its stock was removed.', {
                    date: formatDateTime(purchase.cancelled_at, locale),
                })
            }}
            <template v-if="Number(purchase.paid_amount) > 0">
                {{
                    t(':amount paid to this supplier stays as credit.', {
                        amount: money(purchase.paid_amount),
                    })
                }}
            </template>
        </p>

        <div class="overflow-x-auto rounded-xl border bg-card shadow-xs">
            <table class="w-full min-w-[860px] text-sm">
                <thead
                    class="bg-muted/60 text-left text-xs tracking-wide text-muted-foreground uppercase"
                >
                    <tr>
                        <th class="px-4 py-3">#</th>
                        <th class="px-4 py-3">{{ t('Product') }}</th>
                        <th class="px-4 py-3 text-right">{{ t('Qty') }}</th>
                        <th class="px-4 py-3 text-right">{{ t('Rate') }}</th>
                        <th class="px-4 py-3 text-right">{{ t('Disc %') }}</th>
                        <th class="px-4 py-3 text-right">GST</th>
                        <th class="px-4 py-3 text-right">
                            {{ t('Cost / unit') }}
                        </th>
                        <th class="px-4 py-3 text-right">{{ t('Amount') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <tr v-for="item in purchase.items" :key="item.id">
                        <td class="px-4 py-2.5 text-muted-foreground">
                            {{ item.line_no }}
                        </td>
                        <td class="px-4 py-2.5">
                            <Link
                                v-if="item.product"
                                :href="
                                    movements({
                                        query: { product: item.product.id },
                                    })
                                "
                                class="font-semibold hover:underline"
                                >{{ item.product.name }}</Link
                            >
                            <p class="text-xs text-muted-foreground">
                                {{ item.product?.code }}
                                <template v-if="item.batch_no">
                                    · {{ t('Batch') }}
                                    {{ item.batch_no }}</template
                                >
                                <template v-if="item.expiry_date">
                                    · {{ t('Exp') }}
                                    {{
                                        formatDate(item.expiry_date, locale)
                                    }}</template
                                >
                            </p>
                        </td>
                        <td class="px-4 py-2.5 text-right tabular-nums">
                            {{
                                item.qty_label ??
                                `${qty(item.qty)} ${item.unit ?? ''}`
                            }}
                            <span
                                v-if="Number(item.free_qty) > 0"
                                class="block text-xs text-primary"
                                >+ {{ item.free_label ?? qty(item.free_qty) }}
                                {{ t('free') }}</span
                            >
                            <span
                                v-if="Number(item.returned_qty) > 0"
                                class="block text-xs text-saffron"
                                >{{
                                    t(':qty sent back', {
                                        qty:
                                            item.returned_label ??
                                            qty(item.returned_qty),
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
                        <td class="px-4 py-2.5 text-right tabular-nums">
                            {{
                                Number(item.discount_pct)
                                    ? `${Number(item.discount_pct)}%`
                                    : '—'
                            }}
                        </td>
                        <td class="px-4 py-2.5 text-right tabular-nums">
                            {{ Number(item.gst_rate) }}%
                            <span class="block text-xs text-muted-foreground">{{
                                money(item.tax_amount)
                            }}</span>
                        </td>
                        <td
                            class="px-4 py-2.5 text-right text-muted-foreground tabular-nums"
                        >
                            {{ money(item.unit_cost) }}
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
                <Undo2 class="size-4 text-saffron" />{{
                    t('Sent back to the supplier')
                }}
            </h2>
            <ul class="divide-y text-sm">
                <li
                    v-for="r in purchase.returns"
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
                                t(':amount taken off what you owe', {
                                    amount: money(r.due_reduced),
                                })
                            }}</span
                        >
                        <span
                            v-if="Number(r.refund_amount) > 0"
                            class="block text-xs text-muted-foreground"
                            >{{
                                t(':amount paid back to you (:method)', {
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
                            >{{ t('Print debit note') }}</a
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
                <div class="flex items-center justify-between">
                    <h2 class="flex items-center gap-2 font-bold">
                        <HandCoins class="size-4 text-primary" />{{
                            t('Payments')
                        }}
                    </h2>
                    <Button
                        v-if="
                            purchase.status === 'posted' &&
                            Number(purchase.balance_due) > 0
                        "
                        size="sm"
                        data-test="add-payment"
                        @click="openPayment"
                        ><Plus class="size-4" />{{
                            t('Record payment')
                        }}</Button
                    >
                </div>
                <ul v-if="purchase.payments.length" class="divide-y text-sm">
                    <li
                        v-for="p in purchase.payments"
                        :key="p.id"
                        class="flex justify-between py-2"
                    >
                        <span>
                            {{ formatDate(p.paid_on, locale) }} ·
                            {{ p.method ?? '—' }}
                            <span
                                v-if="p.reference"
                                class="text-muted-foreground"
                                >({{ p.reference }})</span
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
                <div
                    class="mt-auto flex items-baseline justify-between border-t pt-3"
                >
                    <span class="font-semibold">{{ t('Balance due') }}</span>
                    <span
                        class="text-xl font-extrabold tabular-nums"
                        :class="
                            Number(purchase.balance_due) > 0
                                ? 'text-saffron'
                                : 'text-primary'
                        "
                        >{{
                            Number(purchase.balance_due) > 0
                                ? money(purchase.balance_due)
                                : t('Fully paid')
                        }}</span
                    >
                </div>
            </section>

            <dl
                class="grid content-start gap-2 rounded-xl border bg-card p-4 text-sm shadow-xs"
            >
                <div class="flex justify-between">
                    <dt class="text-muted-foreground">
                        {{ t('Items value') }}
                    </dt>
                    <dd class="tabular-nums">
                        {{ money(purchase.gross_amount) }}
                    </dd>
                </div>
                <div
                    v-if="Number(purchase.discount_amount)"
                    class="flex justify-between"
                >
                    <dt class="text-muted-foreground">{{ t('Discount') }}</dt>
                    <dd class="tabular-nums">
                        − {{ money(purchase.discount_amount) }}
                    </dd>
                </div>
                <div class="flex justify-between">
                    <dt class="text-muted-foreground">
                        {{ t('Taxable value') }}
                    </dt>
                    <dd class="tabular-nums">
                        {{ money(purchase.taxable_amount) }}
                    </dd>
                </div>
                <div v-if="purchase.is_interstate" class="flex justify-between">
                    <dt class="text-muted-foreground">IGST</dt>
                    <dd class="tabular-nums">
                        {{ money(purchase.igst_amount) }}
                    </dd>
                </div>
                <template v-else>
                    <div class="flex justify-between">
                        <dt class="text-muted-foreground">CGST</dt>
                        <dd class="tabular-nums">
                            {{ money(purchase.cgst_amount) }}
                        </dd>
                    </div>
                    <div class="flex justify-between">
                        <dt class="text-muted-foreground">SGST</dt>
                        <dd class="tabular-nums">
                            {{ money(purchase.sgst_amount) }}
                        </dd>
                    </div>
                </template>
                <div
                    v-if="Number(purchase.other_charges)"
                    class="flex justify-between"
                >
                    <dt class="text-muted-foreground">
                        {{ t('Other charges') }}
                    </dt>
                    <dd class="tabular-nums">
                        {{ money(purchase.other_charges) }}
                    </dd>
                </div>
                <div
                    v-if="Number(purchase.round_off)"
                    class="flex justify-between"
                >
                    <dt class="text-muted-foreground">{{ t('Round off') }}</dt>
                    <dd class="tabular-nums">
                        {{ money(purchase.round_off) }}
                    </dd>
                </div>
                <div
                    class="mt-1 flex items-baseline justify-between border-t pt-3"
                >
                    <dt class="font-bold">{{ t('Bill total') }}</dt>
                    <dd class="text-2xl font-extrabold tabular-nums">
                        {{ money(purchase.grand_total) }}
                    </dd>
                </div>
                <div
                    v-if="Number(purchase.returned_amount) > 0"
                    class="flex justify-between"
                >
                    <dt class="text-muted-foreground">
                        {{ t('Sent back') }}
                    </dt>
                    <dd class="font-semibold text-saffron tabular-nums">
                        − {{ money(purchase.returned_amount) }}
                    </dd>
                </div>
                <p class="text-xs text-muted-foreground">
                    {{
                        t('Entered by :name, posted :date.', {
                            name: purchase.created_by ?? '—',
                            date: formatDateTime(purchase.posted_at, locale),
                        })
                    }}
                </p>
                <p v-if="purchase.notes" class="text-xs text-muted-foreground">
                    {{ purchase.notes }}
                </p>
            </dl>
        </div>
    </div>

    <Dialog v-model:open="paying">
        <DialogContent class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle>{{ t('Record payment') }}</DialogTitle>
                <DialogDescription>{{
                    t('Balance due :amount', {
                        amount: money(purchase.balance_due),
                    })
                }}</DialogDescription>
            </DialogHeader>
            <form class="grid gap-3" @submit.prevent="savePayment">
                <div class="grid grid-cols-2 gap-3">
                    <div class="grid gap-1.5">
                        <Label for="pay-amount">{{ t('Amount') }}</Label>
                        <Input
                            id="pay-amount"
                            v-model="payment.amount"
                            inputmode="decimal"
                            class="text-right tabular-nums"
                        />
                        <InputError :message="payment.errors.amount" />
                    </div>
                    <div class="grid gap-1.5">
                        <Label for="pay-date">{{ t('Paid on') }}</Label>
                        <Input
                            id="pay-date"
                            v-model="payment.paid_on"
                            type="date"
                            :max="today"
                        />
                        <InputError :message="payment.errors.paid_on" />
                    </div>
                    <div class="grid gap-1.5">
                        <Label for="pay-method">{{ t('Paid by') }}</Label>
                        <select
                            id="pay-method"
                            v-model="payment.payment_method_id"
                            class="h-9 rounded-md border border-input bg-card px-3 text-sm"
                        >
                            <option
                                v-for="m in paymentMethods"
                                :key="m.id"
                                :value="m.id"
                            >
                                {{ m.name }}
                            </option>
                        </select>
                    </div>
                    <div class="grid gap-1.5">
                        <Label for="pay-ref">{{ t('Reference') }}</Label>
                        <Input
                            id="pay-ref"
                            v-model="payment.reference"
                            maxlength="40"
                        />
                    </div>
                </div>
                <DialogFooter>
                    <Button
                        type="submit"
                        :disabled="payment.processing"
                        data-test="save-payment"
                        >{{ t('Save payment') }}</Button
                    >
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>

    <Dialog v-model:open="confirmingCancel">
        <DialogContent class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle>{{
                    t('Cancel :number?', { number: purchase.number })
                }}</DialogTitle>
                <DialogDescription>
                    {{
                        t(
                            'The stock it added will be removed. This cannot be undone; enter the bill again if needed.',
                        )
                    }}
                </DialogDescription>
            </DialogHeader>
            <InputError :message="cancelError" />
            <DialogFooter class="gap-2">
                <Button variant="outline" @click="confirmingCancel = false">{{
                    t('Keep it')
                }}</Button>
                <Button
                    variant="destructive"
                    data-test="confirm-cancel"
                    @click="cancelPurchase"
                    >{{ t('Cancel purchase') }}</Button
                >
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
