<script setup lang="ts">
import { Head, Link, router, setLayoutProps } from '@inertiajs/vue3';
import { AlertTriangle, ArrowLeft, Printer, RotateCcw } from '@lucide/vue';
import { ref } from 'vue';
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
import { useTrans } from '@/composables/useTrans';
import { cashLines, kindLabels } from '@/lib/dayClosing';
import type { CashFigures, DaySummary } from '@/lib/dayClosing';
import { formatDate, formatDateTime, formatMoney } from '@/lib/format';
import { destroy, index, show } from '@/routes/day-closing';

const props = defineProps<{
    closing: CashFigures & {
        id: string;
        closing_date: string;
        counted_cash: string;
        difference: string;
        handed_over: string;
        closing_float: string;
        by: string | null;
        closed_at: string;
        summary: DaySummary | null;
        notes: string | null;
    };
    live: CashFigures | null;
    canReopen: boolean;
}>();

const { t, locale } = useTrans();
const money = (v: string | number) => formatMoney(v, locale.value);

setLayoutProps({
    breadcrumbs: [
        { title: 'Day closing', href: index() },
        {
            title: formatDate(props.closing.closing_date, locale.value),
            href: show(props.closing.id),
        },
    ],
});

const print = () => window.print();

const reopening = ref(false);
const error = ref<string | undefined>();
function reopen(): void {
    router.delete(destroy(props.closing.id).url, {
        onError: (e) => (error.value = e.closing),
    });
}

const tone = (v: string) =>
    Number(v) === 0
        ? 'text-muted-foreground'
        : Number(v) < 0
          ? 'text-destructive'
          : 'text-primary';
</script>

<template>
    <Head :title="t('Day closing')" />

    <div class="mx-auto flex w-full max-w-3xl flex-col gap-5 p-4 md:p-6">
        <header class="flex flex-wrap items-start justify-between gap-4">
            <div>
                <p class="text-sm text-muted-foreground">
                    {{ t('Day closing') }}
                </p>
                <h1 class="text-2xl font-extrabold tracking-tight">
                    {{ formatDate(closing.closing_date, locale) }}
                </h1>
                <p class="text-sm text-muted-foreground">
                    {{ t('Closed') }}
                    {{ formatDateTime(closing.closed_at, locale) }}
                    <template v-if="closing.by"> · {{ closing.by }}</template>
                </p>
                <p v-if="closing.notes" class="mt-1 text-sm">
                    {{ closing.notes }}
                </p>
            </div>
            <div class="flex gap-2 print:hidden">
                <Button variant="outline" @click="print"
                    ><Printer class="size-4" />{{ t('Print') }}</Button
                >
                <Button
                    v-if="canReopen"
                    variant="outline"
                    data-test="reopen-day"
                    @click="
                        error = undefined;
                        reopening = true;
                    "
                    ><RotateCcw class="size-4" />{{ t('Reopen') }}</Button
                >
            </div>
        </header>

        <div
            v-if="live"
            class="flex gap-3 rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-500/40 dark:bg-amber-500/10 dark:text-amber-200"
        >
            <AlertTriangle class="mt-0.5 size-4 shrink-0" />
            <p>
                {{
                    t(
                        'Cash for this day changed after it was closed (a bill cancelled or a payment entered later). Expected cash is now :amount instead of :old.',
                        {
                            amount: money(live.expected_cash),
                            old: money(closing.expected_cash),
                        },
                    )
                }}
                <template v-if="canReopen">{{
                    t('Reopen and close again to record it.')
                }}</template>
            </p>
        </div>

        <section class="rounded-xl border bg-card shadow-xs">
            <dl class="divide-y text-sm">
                <div
                    v-for="line in cashLines"
                    :key="line.key"
                    class="flex justify-between px-4 py-2.5"
                >
                    <dt>{{ t(line.label) }}</dt>
                    <dd class="tabular-nums">
                        {{
                            line.sign < 0 && Number(closing[line.key]) > 0
                                ? '−'
                                : ''
                        }}{{ money(closing[line.key]) }}
                        <span
                            v-if="live && live[line.key] !== closing[line.key]"
                            class="ml-2 text-xs text-amber-700 dark:text-amber-300"
                            >{{ t('now') }} {{ money(live[line.key]) }}</span
                        >
                    </dd>
                </div>
                <div
                    class="flex justify-between bg-muted/50 px-4 py-2.5 font-bold"
                >
                    <dt>{{ t('Expected cash') }}</dt>
                    <dd class="tabular-nums">
                        {{ money(closing.expected_cash) }}
                    </dd>
                </div>
                <div class="flex justify-between px-4 py-2.5 font-bold">
                    <dt>{{ t('Cash counted') }}</dt>
                    <dd class="tabular-nums">
                        {{ money(closing.counted_cash) }}
                    </dd>
                </div>
                <div class="flex justify-between px-4 py-2.5">
                    <dt>{{ t('Difference') }}</dt>
                    <dd
                        class="font-semibold tabular-nums"
                        :class="tone(closing.difference)"
                    >
                        {{ money(closing.difference) }}
                    </dd>
                </div>
                <div class="flex justify-between px-4 py-2.5">
                    <dt>{{ t('Taken out (bank / owner)') }}</dt>
                    <dd class="tabular-nums">
                        {{ money(closing.handed_over) }}
                    </dd>
                </div>
                <div
                    class="flex justify-between bg-muted/50 px-4 py-2.5 font-bold"
                >
                    <dt>{{ t('Left in the drawer for tomorrow') }}</dt>
                    <dd class="tabular-nums">
                        {{ money(closing.closing_float) }}
                    </dd>
                </div>
            </dl>
        </section>

        <p
            v-if="closing.summary?.carried"
            class="rounded-xl border border-amber-300 bg-amber-50 px-4 py-2.5 text-sm text-amber-900 dark:border-amber-500/40 dark:bg-amber-500/10 dark:text-amber-200"
        >
            {{
                t(
                    'Opening cash includes :cash from :from to :to, days that were not closed (float left was :float).',
                    {
                        cash: money(closing.summary.carried.cash),
                        from: formatDate(closing.summary.carried.from, locale),
                        to: formatDate(closing.summary.carried.to, locale),
                        float: money(closing.summary.carried.float),
                    },
                )
            }}
        </p>

        <section
            v-if="closing.summary"
            class="rounded-xl border bg-card p-4 text-sm shadow-xs"
        >
            <h2 class="mb-2 font-bold">{{ t('Sales that day') }}</h2>
            <p>
                {{
                    t(':count bills · :amount', {
                        count: closing.summary.bills,
                        amount: money(closing.summary.sales),
                    })
                }}
                <template v-if="closing.summary.cancelled_bills">
                    ·
                    {{
                        t(':count cancelled', {
                            count: closing.summary.cancelled_bills,
                        })
                    }}</template
                >
                <template v-if="closing.summary.returns">
                    ·
                    {{
                        t(':count returns · :amount', {
                            count: closing.summary.returns,
                            amount: money(closing.summary.returns_total ?? '0'),
                        })
                    }}</template
                >
            </p>
            <div class="mt-2 flex flex-wrap gap-2">
                <span
                    v-for="(amount, kind) in closing.summary.sales_by_kind"
                    :key="kind"
                    class="rounded-full bg-muted px-3 py-1"
                    >{{ t(kindLabels[kind] ?? String(kind)) }}
                    <b class="tabular-nums">{{ money(amount) }}</b></span
                >
                <span class="rounded-full bg-muted px-3 py-1"
                    >{{ t('Credit') }}
                    <b class="tabular-nums">{{
                        money(closing.summary.credit_given)
                    }}</b></span
                >
            </div>
            <template
                v-if="Object.keys(closing.summary.received_by_kind).length"
            >
                <h3 class="mt-3 mb-1 font-semibold">
                    {{ t('Credit paid back that day') }}
                </h3>
                <div class="flex flex-wrap gap-2">
                    <span
                        v-for="(amount, kind) in closing.summary
                            .received_by_kind"
                        :key="kind"
                        class="rounded-full bg-muted px-3 py-1"
                        >{{ t(kindLabels[kind] ?? String(kind)) }}
                        <b class="tabular-nums">{{ money(amount) }}</b></span
                    >
                </div>
            </template>
        </section>

        <div class="print:hidden">
            <Button variant="outline" as-child>
                <Link :href="index()"
                    ><ArrowLeft class="size-4" />{{ t('Back') }}</Link
                >
            </Button>
        </div>
    </div>

    <Dialog :open="reopening" @update:open="(v) => (reopening = v)">
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{ t('Reopen this day?') }}</DialogTitle>
                <DialogDescription>{{
                    t(
                        'The closing is removed so you can count and close the day again. Expenses for the day can be changed while it is open.',
                    )
                }}</DialogDescription>
            </DialogHeader>
            <InputError :message="error" />
            <DialogFooter>
                <Button variant="outline" @click="reopening = false">{{
                    t('Back')
                }}</Button>
                <Button
                    variant="destructive"
                    data-test="confirm-reopen"
                    @click="reopen"
                    >{{ t('Reopen') }}</Button
                >
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
