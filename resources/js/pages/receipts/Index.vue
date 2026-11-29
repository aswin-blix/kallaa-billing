<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { HandCoins } from '@lucide/vue';
import { computed, onMounted, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import Pagination from '@/components/Pagination.vue';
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
import { formatDate, formatMoney } from '@/lib/format';
import {
    cancel as cancelReceipt,
    index,
    store as storeReceipt,
} from '@/routes/receipts';

type Due = {
    customer: { id: string; code: string; name: string; phone: string | null };
    due: string;
    /** Still owed from before the app (any store can collect it); part of due. */
    opening_due: string;
    bills: number;
    oldest: string | null;
};

const props = defineProps<{
    dues: Due[];
    receipts: {
        data: {
            id: string;
            number: string;
            received_on: string;
            customer: string | null;
            amount: string;
            method: string | null;
            reference: string | null;
            bills: number;
            opening_paid: string;
            by: string | null;
            cancelled: boolean;
            cancel_reason: string | null;
        }[];
        last_page: number;
        links: { url: string | null; label: string; active: boolean }[];
    };
    paymentMethods: { id: string; name: string; kind: string }[];
    selected: string | null;
    canCancel: boolean;
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Receive payment', href: index() }] },
});

const { t, locale } = useTrans();
const money = (v: string | number) => formatMoney(v, locale.value);
const today = new Date().toLocaleDateString('en-CA');
const totalDue = computed(() =>
    props.dues.reduce((a, d) => a + Number(d.due), 0),
);

const open = ref(false);
const current = ref<Due | null>(null);
const form = useForm({
    customer_id: '',
    amount: '',
    payment_method_id: props.paymentMethods[0]?.id ?? '',
    received_on: today,
    reference: '',
    notes: '',
});

function receive(d: Due): void {
    current.value = d;
    form.reset();
    form.clearErrors();
    form.customer_id = d.customer.id;
    form.amount = String(Number(d.due));
    open.value = true;
}

function save(): void {
    form.post(storeReceipt().url, {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    });
}

/** A receipt entered by mistake: the bills (and opening due) are owed again. */
function cancel(r: { id: string; number: string }): void {
    const reason = window.prompt(
        t('Cancel receipt :number? Say why (optional):', { number: r.number }),
        '',
    );
    if (reason === null) return;
    router.post(
        cancelReceipt(r.id).url,
        { reason: reason || null },
        { preserveScroll: true },
    );
}

onMounted(() => {
    const d = props.dues.find((x) => x.customer.id === props.selected);
    if (d) receive(d);
});
</script>

<template>
    <Head :title="t('Receive payment')" />

    <div class="mx-auto flex w-full max-w-6xl flex-col gap-5 p-4 md:p-6">
        <header>
            <h1 class="text-2xl font-extrabold tracking-tight">
                {{ t('Receive payment') }}
            </h1>
            <p class="text-sm text-muted-foreground">
                {{
                    t(
                        'Money from customers against their credit bills. Oldest bills are paid off first.',
                    )
                }}
            </p>
        </header>

        <div class="grid gap-5 lg:grid-cols-[1fr_1.2fr]">
            <section class="rounded-xl border bg-card shadow-xs">
                <div
                    class="flex items-baseline justify-between border-b px-4 py-3"
                >
                    <h2 class="font-bold">{{ t('Customers who owe') }}</h2>
                    <span class="font-extrabold text-saffron tabular-nums">{{
                        money(totalDue)
                    }}</span>
                </div>
                <ul class="divide-y">
                    <li
                        v-for="d in dues"
                        :key="d.customer.id"
                        class="flex items-center justify-between gap-3 px-4 py-3"
                    >
                        <div class="min-w-0 text-sm">
                            <p class="font-semibold">{{ d.customer.name }}</p>
                            <p class="text-xs text-muted-foreground">
                                {{ d.customer.phone ?? d.customer.code }}
                                <template v-if="d.bills && d.oldest">
                                    ·
                                    {{
                                        t(
                                            d.bills === 1
                                                ? '1 bill since :date'
                                                : ':count bills since :date',
                                            {
                                                count: d.bills,
                                                date: formatDate(
                                                    d.oldest,
                                                    locale,
                                                ),
                                            },
                                        )
                                    }}
                                </template>
                                <template v-if="Number(d.opening_due) > 0">
                                    ·
                                    {{
                                        t('Opening due :amount', {
                                            amount: money(d.opening_due),
                                        })
                                    }}
                                </template>
                            </p>
                        </div>
                        <div class="flex items-center gap-3">
                            <span class="font-bold text-saffron tabular-nums">{{
                                money(d.due)
                            }}</span>
                            <Button
                                size="sm"
                                :data-test="`receive-${d.customer.code}`"
                                @click="receive(d)"
                                ><HandCoins class="size-4" />{{
                                    t('Receive')
                                }}</Button
                            >
                        </div>
                    </li>
                    <li
                        v-if="!dues.length"
                        class="px-4 py-10 text-center text-sm text-muted-foreground"
                    >
                        {{ t('No customer owes this store anything.') }}
                    </li>
                </ul>
            </section>

            <section
                class="overflow-x-auto rounded-xl border bg-card shadow-xs"
            >
                <h2 class="border-b px-4 py-3 font-bold">
                    {{ t('Recent receipts') }}
                </h2>
                <table class="w-full min-w-[520px] text-sm">
                    <thead
                        class="bg-muted/60 text-left text-xs tracking-wide text-muted-foreground uppercase"
                    >
                        <tr>
                            <th class="px-4 py-2">{{ t('Date') }}</th>
                            <th class="px-4 py-2">{{ t('Receipt no.') }}</th>
                            <th class="px-4 py-2">{{ t('Customer') }}</th>
                            <th class="px-4 py-2 text-right">
                                {{ t('Amount') }}
                            </th>
                            <th v-if="canCancel" class="px-4 py-2"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr
                            v-for="r in receipts.data"
                            :key="r.id"
                            :class="r.cancelled ? 'text-muted-foreground' : ''"
                        >
                            <td class="px-4 py-2 whitespace-nowrap">
                                {{ formatDate(r.received_on, locale) }}
                            </td>
                            <td class="px-4 py-2 font-mono text-xs">
                                {{ r.number }}
                            </td>
                            <td class="px-4 py-2">
                                {{ r.customer }}
                                <span
                                    class="block text-xs text-muted-foreground"
                                    >{{ r.method
                                    }}<template v-if="r.reference">
                                        ({{ r.reference }})</template
                                    >
                                    ·
                                    {{
                                        t(
                                            r.bills === 1
                                                ? '1 bill'
                                                : ':count bills',
                                            {
                                                count: r.bills,
                                            },
                                        )
                                    }}</span
                                >
                            </td>
                            <td
                                class="px-4 py-2 text-right font-semibold tabular-nums"
                                :class="r.cancelled ? 'line-through' : ''"
                            >
                                {{ money(r.amount) }}
                                <span
                                    v-if="r.cancelled"
                                    class="block text-xs font-normal no-underline"
                                    :title="r.cancel_reason ?? ''"
                                    >{{ t('Cancelled') }}</span
                                >
                            </td>
                            <td v-if="canCancel" class="px-2 py-2 text-right">
                                <Button
                                    v-if="!r.cancelled"
                                    size="sm"
                                    variant="ghost"
                                    :data-test="`cancel-receipt-${r.number}`"
                                    @click="cancel(r)"
                                    >{{ t('Cancel') }}</Button
                                >
                            </td>
                        </tr>
                        <tr v-if="!receipts.data.length">
                            <td
                                :colspan="canCancel ? 5 : 4"
                                class="px-4 py-10 text-center text-muted-foreground"
                            >
                                {{ t('No receipts yet.') }}
                            </td>
                        </tr>
                    </tbody>
                </table>
                <div class="p-3">
                    <Pagination
                        :links="receipts.links"
                        :last-page="receipts.last_page"
                    />
                </div>
            </section>
        </div>
    </div>

    <Dialog v-model:open="open">
        <DialogContent class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle>{{
                    t('Receive from :name', {
                        name: current?.customer.name ?? '',
                    })
                }}</DialogTitle>
                <DialogDescription>{{
                    t('Owes :amount on :count bills.', {
                        amount: money(current?.due ?? 0),
                        count: current?.bills ?? 0,
                    })
                }}</DialogDescription>
            </DialogHeader>
            <form class="grid gap-3" @submit.prevent="save">
                <div class="grid grid-cols-2 gap-3">
                    <div class="grid gap-1.5">
                        <Label for="rc-amount">{{ t('Amount') }}</Label>
                        <Input
                            id="rc-amount"
                            v-model="form.amount"
                            inputmode="decimal"
                            class="text-right tabular-nums"
                        />
                        <InputError :message="form.errors.amount" />
                    </div>
                    <div class="grid gap-1.5">
                        <Label for="rc-date">{{ t('Received on') }}</Label>
                        <Input
                            id="rc-date"
                            v-model="form.received_on"
                            type="date"
                            :max="today"
                        />
                        <InputError :message="form.errors.received_on" />
                    </div>
                    <div class="grid gap-1.5">
                        <Label for="rc-method">{{ t('Paid by') }}</Label>
                        <select
                            id="rc-method"
                            v-model="form.payment_method_id"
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
                        <InputError :message="form.errors.payment_method_id" />
                    </div>
                    <div class="grid gap-1.5">
                        <Label for="rc-ref">{{ t('Reference') }}</Label>
                        <Input
                            id="rc-ref"
                            v-model="form.reference"
                            maxlength="40"
                        />
                    </div>
                </div>
                <InputError :message="form.errors.customer_id" />
                <DialogFooter>
                    <Button
                        type="submit"
                        :disabled="form.processing"
                        data-test="save-receipt"
                        >{{ t('Save receipt') }}</Button
                    >
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
