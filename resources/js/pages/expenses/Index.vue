<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { Ban, Plus } from '@lucide/vue';
import { ref, watch } from 'vue';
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
import { cancel, index, store } from '@/routes/expenses';

type Row = {
    id: string;
    number: string;
    spent_on: string;
    category: string | null;
    amount: string;
    method: string | null;
    paid_to: string | null;
    reference: string | null;
    notes: string | null;
    by: string | null;
    cancelled: boolean;
};

const props = defineProps<{
    expenses: {
        data: Row[];
        last_page: number;
        links: { url: string | null; label: string; active: boolean }[];
    };
    filters: { from: string; to: string; category: string | null };
    total: string;
    byCategory: { name: string; total: string }[];
    categories: { id: string; name: string }[];
    paymentMethods: { id: string; name: string; kind: string }[];
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Expenses', href: index() }] },
});

const { t, locale } = useTrans();
const money = (v: string | number) => formatMoney(v, locale.value);
const today = new Date().toLocaleDateString('en-CA');

const from = ref(props.filters.from);
const to = ref(props.filters.to);
const category = ref(props.filters.category ?? '');
watch([from, to, category], () =>
    router.get(
        index(),
        {
            from: from.value || undefined,
            to: to.value || undefined,
            category: category.value || undefined,
        },
        { preserveState: true, preserveScroll: true, replace: true },
    ),
);

const open = ref(false);
const cash = props.paymentMethods.find((m) => m.kind === 'cash');
const form = useForm({
    expense_category_id: props.categories[0]?.id ?? '',
    payment_method_id: cash?.id ?? props.paymentMethods[0]?.id ?? '',
    amount: '',
    spent_on: today,
    paid_to: '',
    reference: '',
    notes: '',
});

function add(): void {
    form.reset();
    form.clearErrors();
    open.value = true;
}

function save(): void {
    form.post(store().url, {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    });
}

const cancelling = ref<Row | null>(null);
const cancelError = ref<string | undefined>();
function confirmCancel(): void {
    if (!cancelling.value) return;
    router.post(
        cancel(cancelling.value.id),
        {},
        {
            preserveScroll: true,
            onSuccess: () => (cancelling.value = null),
            onError: (e) => (cancelError.value = e.expense),
        },
    );
}
</script>

<template>
    <Head :title="t('Expenses')" />

    <div class="mx-auto flex w-full max-w-6xl flex-col gap-5 p-4 md:p-6">
        <header class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="text-2xl font-extrabold tracking-tight">
                    {{ t('Expenses') }}
                </h1>
                <p class="text-sm text-muted-foreground">
                    {{
                        t(
                            'Money spent from this store. Cash expenses come out of the day closing.',
                        )
                    }}
                </p>
            </div>
            <Button data-test="add-expense" @click="add"
                ><Plus class="size-4" />{{ t('Add expense') }}</Button
            >
        </header>

        <div class="grid gap-3 md:grid-cols-[1fr_2fr]">
            <div class="rounded-xl border bg-card p-4 shadow-xs">
                <p
                    class="text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                >
                    {{ t('Spent in this period') }}
                </p>
                <p class="text-2xl font-extrabold tabular-nums">
                    {{ money(total) }}
                </p>
            </div>
            <div class="rounded-xl border bg-card p-4 shadow-xs">
                <p
                    class="mb-2 text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                >
                    {{ t('By category') }}
                </p>
                <div v-if="byCategory.length" class="flex flex-wrap gap-2">
                    <span
                        v-for="c in byCategory"
                        :key="c.name"
                        class="rounded-full bg-muted px-3 py-1 text-sm"
                        >{{ c.name }}
                        <b class="tabular-nums">{{ money(c.total) }}</b></span
                    >
                </div>
                <p v-else class="text-sm text-muted-foreground">—</p>
            </div>
        </div>

        <div class="flex flex-wrap items-center gap-3">
            <Input
                v-model="from"
                type="date"
                class="w-40"
                :aria-label="t('From')"
            />
            <Input
                v-model="to"
                type="date"
                class="w-40"
                :aria-label="t('To')"
            />
            <select
                v-model="category"
                class="h-9 rounded-md border border-input bg-card px-3 text-sm"
                :aria-label="t('Category')"
            >
                <option value="">{{ t('All categories') }}</option>
                <option v-for="c in categories" :key="c.id" :value="c.id">
                    {{ c.name }}
                </option>
            </select>
        </div>

        <div class="overflow-x-auto rounded-xl border bg-card shadow-xs">
            <table class="w-full min-w-[680px] text-sm">
                <thead
                    class="bg-muted/60 text-left text-xs tracking-wide text-muted-foreground uppercase"
                >
                    <tr>
                        <th class="px-4 py-3">{{ t('Date') }}</th>
                        <th class="px-4 py-3">{{ t('Category') }}</th>
                        <th class="px-4 py-3">{{ t('Paid to') }}</th>
                        <th class="px-4 py-3">{{ t('Paid by') }}</th>
                        <th class="px-4 py-3 text-right">{{ t('Amount') }}</th>
                        <th class="w-10"></th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <tr
                        v-for="e in expenses.data"
                        :key="e.id"
                        :class="e.cancelled ? 'text-muted-foreground' : ''"
                    >
                        <td class="px-4 py-2.5 whitespace-nowrap">
                            {{ formatDate(e.spent_on, locale) }}
                            <span
                                class="block font-mono text-xs text-muted-foreground"
                                >{{ e.number }}</span
                            >
                        </td>
                        <td class="px-4 py-2.5 font-semibold">
                            {{ e.category }}
                            <span
                                v-if="e.cancelled"
                                class="ml-1 rounded-full bg-destructive/10 px-2 py-0.5 text-xs text-destructive"
                                >{{ t('Cancelled') }}</span
                            >
                            <span
                                v-if="e.notes"
                                class="block text-xs font-normal text-muted-foreground"
                                >{{ e.notes }}</span
                            >
                        </td>
                        <td class="px-4 py-2.5">{{ e.paid_to ?? '—' }}</td>
                        <td class="px-4 py-2.5">
                            {{ e.method ?? '—' }}
                            <span
                                v-if="e.reference"
                                class="text-xs text-muted-foreground"
                                >({{ e.reference }})</span
                            >
                        </td>
                        <td
                            class="px-4 py-2.5 text-right font-semibold tabular-nums"
                            :class="e.cancelled ? 'line-through' : ''"
                        >
                            {{ money(e.amount) }}
                        </td>
                        <td class="pr-2">
                            <Button
                                v-if="!e.cancelled"
                                variant="ghost"
                                size="icon"
                                class="size-8 text-muted-foreground"
                                :aria-label="t('Cancel expense')"
                                @click="
                                    cancelError = undefined;
                                    cancelling = e;
                                "
                                ><Ban class="size-4"
                            /></Button>
                        </td>
                    </tr>
                    <tr v-if="!expenses.data.length">
                        <td
                            colspan="6"
                            class="px-4 py-12 text-center text-muted-foreground"
                        >
                            {{ t('No expenses in this period.') }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <Pagination :links="expenses.links" :last-page="expenses.last_page" />
    </div>

    <Dialog v-model:open="open">
        <DialogContent class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle>{{ t('Add expense') }}</DialogTitle>
                <DialogDescription>{{
                    t(
                        'Manage the list of categories under Masters → Expense categories.',
                    )
                }}</DialogDescription>
            </DialogHeader>
            <form class="grid gap-3" @submit.prevent="save">
                <div class="grid grid-cols-2 gap-3">
                    <div class="grid gap-1.5">
                        <Label for="ex-category">{{ t('Category') }}</Label>
                        <select
                            id="ex-category"
                            v-model="form.expense_category_id"
                            class="h-9 rounded-md border border-input bg-card px-3 text-sm"
                        >
                            <option
                                v-for="c in categories"
                                :key="c.id"
                                :value="c.id"
                            >
                                {{ c.name }}
                            </option>
                        </select>
                        <InputError
                            :message="form.errors.expense_category_id"
                        />
                    </div>
                    <div class="grid gap-1.5">
                        <Label for="ex-amount">{{ t('Amount') }}</Label>
                        <Input
                            id="ex-amount"
                            v-model="form.amount"
                            inputmode="decimal"
                            class="text-right tabular-nums"
                        />
                        <InputError :message="form.errors.amount" />
                    </div>
                    <div class="grid gap-1.5">
                        <Label for="ex-date">{{ t('Date') }}</Label>
                        <Input
                            id="ex-date"
                            v-model="form.spent_on"
                            type="date"
                            :max="today"
                        />
                        <InputError :message="form.errors.spent_on" />
                    </div>
                    <div class="grid gap-1.5">
                        <Label for="ex-method">{{ t('Paid by') }}</Label>
                        <select
                            id="ex-method"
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
                    </div>
                    <div class="grid gap-1.5">
                        <Label for="ex-to">{{ t('Paid to') }}</Label>
                        <Input
                            id="ex-to"
                            v-model="form.paid_to"
                            maxlength="120"
                        />
                    </div>
                    <div class="grid gap-1.5">
                        <Label for="ex-ref">{{ t('Reference') }}</Label>
                        <Input
                            id="ex-ref"
                            v-model="form.reference"
                            maxlength="40"
                        />
                    </div>
                    <div class="col-span-2 grid gap-1.5">
                        <Label for="ex-notes">{{ t('Notes') }}</Label>
                        <Input
                            id="ex-notes"
                            v-model="form.notes"
                            maxlength="300"
                        />
                    </div>
                </div>
                <DialogFooter>
                    <Button
                        type="submit"
                        :disabled="form.processing"
                        data-test="save-expense"
                        >{{ t('Save expense') }}</Button
                    >
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>

    <Dialog
        :open="!!cancelling"
        @update:open="(v) => !v && (cancelling = null)"
    >
        <DialogContent class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle>{{ t('Cancel this expense?') }}</DialogTitle>
                <DialogDescription>
                    {{ cancelling?.category }} ·
                    {{ money(cancelling?.amount ?? 0) }} ·
                    {{ formatDate(cancelling?.spent_on, locale) }}
                </DialogDescription>
            </DialogHeader>
            <InputError :message="cancelError" />
            <DialogFooter class="gap-2">
                <Button variant="outline" @click="cancelling = null">{{
                    t('Keep it')
                }}</Button>
                <Button
                    variant="destructive"
                    data-test="confirm-cancel-expense"
                    @click="confirmCancel"
                    >{{ t('Cancel expense') }}</Button
                >
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
