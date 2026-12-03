<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { AlertTriangle, Moon } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import Pagination from '@/components/Pagination.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTrans } from '@/composables/useTrans';
import { cashLines, kindLabels } from '@/lib/dayClosing';
import type { CashFigures, DaySummary } from '@/lib/dayClosing';
import { formatDate, formatMoney } from '@/lib/format';
import { index, show, store } from '@/routes/day-closing';

type Closing = CashFigures & {
    id: string;
    closing_date: string;
    counted_cash: string;
    difference: string;
    handed_over: string;
    closing_float: string;
    by: string | null;
    changed: boolean;
    can_reopen: boolean;
};

const props = defineProps<{
    date: string;
    today: string;
    preview: (CashFigures & { summary: DaySummary }) | null;
    closedId: string | null;
    tooEarly: boolean;
    latestDate: string | null;
    closings: {
        data: Closing[];
        last_page: number;
        links: { url: string | null; label: string; active: boolean }[];
    };
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Day closing', href: index() }] },
});

const { t, locale } = useTrans();
const money = (v: string | number) => formatMoney(v, locale.value);

const date = ref(props.date);
watch(date, (d) =>
    router.get(
        index(),
        { date: d || undefined },
        { preserveState: false, preserveScroll: true, replace: true },
    ),
);

const form = useForm({
    closing_date: props.date,
    counted_cash: '',
    handed_over: '',
    notes: '',
});
const difference = computed(() =>
    form.counted_cash === '' || !props.preview
        ? null
        : Number(form.counted_cash) - Number(props.preview.expected_cash),
);
const float = computed(() =>
    form.counted_cash === ''
        ? null
        : Number(form.counted_cash) - Number(form.handed_over || 0),
);

function save(): void {
    form.post(store().url, { preserveScroll: true });
}

const tone = (v: number | string | null) =>
    v === null || Number(v) === 0
        ? 'text-muted-foreground'
        : Number(v) < 0
          ? 'text-destructive'
          : 'text-primary';
</script>

<template>
    <Head :title="t('Day closing')" />

    <div class="mx-auto flex w-full max-w-6xl flex-col gap-5 p-4 md:p-6">
        <header class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1
                    class="flex items-center gap-2 text-2xl font-extrabold tracking-tight"
                >
                    <Moon class="size-6 text-primary" />{{ t('Day closing') }}
                </h1>
                <p class="text-sm text-muted-foreground">
                    {{
                        t(
                            'Count the cash drawer at the end of the day. Kallaa shows what should be there and keeps the float for tomorrow.',
                        )
                    }}
                </p>
            </div>
            <label class="flex items-center gap-2 text-sm"
                >{{ t('Day') }}
                <Input
                    v-model="date"
                    type="date"
                    class="w-44"
                    :max="today"
                    data-test="closing-date"
            /></label>
        </header>

        <div
            v-if="closedId"
            class="rounded-xl border bg-card px-4 py-6 text-center"
        >
            {{ t('This day is already closed.') }}
            <Link :href="show(closedId)" class="font-semibold text-primary">{{
                t('Open the closing')
            }}</Link>
        </div>
        <div
            v-else-if="tooEarly"
            class="rounded-xl border bg-card px-4 py-6 text-center text-muted-foreground"
        >
            {{
                t('Days are closed in order. The last closed day is :date.', {
                    date: latestDate ? formatDate(latestDate, locale) : '',
                })
            }}
        </div>

        <div v-else-if="preview" class="grid gap-4 lg:grid-cols-[3fr_2fr]">
            <section class="rounded-xl border bg-card shadow-xs">
                <h2 class="border-b px-4 py-3 font-bold">
                    {{ t('Cash in the drawer') }} ·
                    {{ formatDate(date, locale) }}
                </h2>
                <p
                    v-if="preview.summary.carried"
                    class="border-b bg-amber-50 px-4 py-2.5 text-sm text-amber-900 dark:bg-amber-500/10 dark:text-amber-200"
                    data-test="carried-days"
                >
                    {{
                        t(
                            'Opening cash includes :cash from :from to :to, days that were not closed (float left was :float).',
                            {
                                cash: money(preview.summary.carried.cash),
                                from: formatDate(
                                    preview.summary.carried.from,
                                    locale,
                                ),
                                to: formatDate(
                                    preview.summary.carried.to,
                                    locale,
                                ),
                                float: money(preview.summary.carried.float),
                            },
                        )
                    }}
                </p>
                <dl class="divide-y text-sm">
                    <div
                        v-for="line in cashLines"
                        :key="line.key"
                        class="flex justify-between px-4 py-2.5"
                    >
                        <dt>{{ t(line.label) }}</dt>
                        <dd
                            class="tabular-nums"
                            :class="
                                line.sign < 0 && Number(preview[line.key]) > 0
                                    ? 'text-destructive'
                                    : ''
                            "
                        >
                            {{
                                line.sign < 0 && Number(preview[line.key]) > 0
                                    ? '−'
                                    : ''
                            }}{{ money(preview[line.key]) }}
                        </dd>
                    </div>
                    <div
                        class="flex justify-between bg-muted/50 px-4 py-3 text-base font-extrabold"
                    >
                        <dt>{{ t('Expected cash') }}</dt>
                        <dd class="tabular-nums" data-test="expected-cash">
                            {{ money(preview.expected_cash) }}
                        </dd>
                    </div>
                </dl>
                <div
                    class="grid gap-2 border-t px-4 py-3 text-sm text-muted-foreground sm:grid-cols-2"
                >
                    <p>
                        {{
                            t(':count bills · :amount', {
                                count: preview.summary.bills,
                                amount: money(preview.summary.sales),
                            })
                        }}
                        <template v-if="preview.summary.cancelled_bills">
                            ·
                            {{
                                t(':count cancelled', {
                                    count: preview.summary.cancelled_bills,
                                })
                            }}</template
                        >
                        <template v-if="preview.summary.returns">
                            ·
                            {{
                                t(':count returns · :amount', {
                                    count: preview.summary.returns,
                                    amount: money(
                                        preview.summary.returns_total ?? '0',
                                    ),
                                })
                            }}</template
                        >
                    </p>
                    <p>
                        <template
                            v-for="(amount, kind) in preview.summary
                                .sales_by_kind"
                            :key="kind"
                            >{{ t(kindLabels[kind] ?? String(kind)) }}
                            <b class="text-foreground">{{ money(amount) }}</b>
                            ·
                        </template>
                        {{ t('Credit') }}
                        <b class="text-foreground">{{
                            money(preview.summary.credit_given)
                        }}</b>
                    </p>
                </div>
            </section>

            <section
                class="flex flex-col gap-4 rounded-xl border bg-card p-4 shadow-xs"
            >
                <div class="grid gap-1.5">
                    <Label for="counted">{{ t('Cash counted') }}</Label>
                    <Input
                        id="counted"
                        v-model="form.counted_cash"
                        inputmode="decimal"
                        class="h-12 text-right text-xl font-bold tabular-nums"
                        placeholder="0"
                        data-test="counted-cash"
                    />
                    <InputError :message="form.errors.counted_cash" />
                    <p
                        v-if="difference !== null"
                        class="text-right text-sm font-semibold"
                        :class="tone(difference)"
                    >
                        {{
                            difference === 0
                                ? t('Matches')
                                : difference < 0
                                  ? t(':amount short', {
                                        amount: money(-difference),
                                    })
                                  : t(':amount extra', {
                                        amount: money(difference),
                                    })
                        }}
                    </p>
                </div>
                <div class="grid gap-1.5">
                    <Label for="handed">{{
                        t('Taken out (bank / owner)')
                    }}</Label>
                    <Input
                        id="handed"
                        v-model="form.handed_over"
                        inputmode="decimal"
                        class="text-right tabular-nums"
                        placeholder="0"
                        data-test="handed-over"
                    />
                    <InputError :message="form.errors.handed_over" />
                </div>
                <div
                    class="flex justify-between rounded-lg bg-muted/60 px-3 py-2 text-sm"
                >
                    <span>{{ t('Left in the drawer for tomorrow') }}</span>
                    <b class="tabular-nums">{{
                        float === null ? '—' : money(float)
                    }}</b>
                </div>
                <div class="grid gap-1.5">
                    <Label for="notes">{{ t('Notes') }}</Label>
                    <Input id="notes" v-model="form.notes" />
                </div>
                <InputError :message="form.errors.closing_date" />
                <Button
                    :disabled="form.processing || form.counted_cash === ''"
                    data-test="close-day"
                    @click="save"
                    >{{ t('Close the day') }}</Button
                >
            </section>
        </div>

        <h2 class="mt-2 text-lg font-bold">{{ t('Past closings') }}</h2>
        <div class="overflow-x-auto rounded-xl border bg-card shadow-xs">
            <table class="w-full min-w-[720px] text-sm">
                <thead
                    class="bg-muted/60 text-left text-xs tracking-wide text-muted-foreground uppercase"
                >
                    <tr>
                        <th class="px-4 py-3">{{ t('Day') }}</th>
                        <th class="px-4 py-3 text-right">
                            {{ t('Expected') }}
                        </th>
                        <th class="px-4 py-3 text-right">
                            {{ t('Counted') }}
                        </th>
                        <th class="px-4 py-3 text-right">
                            {{ t('Difference') }}
                        </th>
                        <th class="px-4 py-3 text-right">
                            {{ t('Taken out') }}
                        </th>
                        <th class="px-4 py-3 text-right">{{ t('Float') }}</th>
                        <th class="px-4 py-3">{{ t('By') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <tr
                        v-for="c in closings.data"
                        :key="c.id"
                        class="cursor-pointer hover:bg-muted/40"
                        @click="router.visit(show(c.id))"
                    >
                        <td class="px-4 py-2.5 whitespace-nowrap">
                            <Link
                                :href="show(c.id)"
                                class="font-semibold hover:underline"
                                >{{ formatDate(c.closing_date, locale) }}</Link
                            >
                            <span
                                v-if="c.changed"
                                class="ml-2 inline-flex items-center gap-1 rounded-full bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-900 dark:bg-amber-500/15 dark:text-amber-300"
                                ><AlertTriangle class="size-3" />{{
                                    t('Changed since closing')
                                }}</span
                            >
                        </td>
                        <td class="px-4 py-2.5 text-right tabular-nums">
                            {{ money(c.expected_cash) }}
                        </td>
                        <td class="px-4 py-2.5 text-right tabular-nums">
                            {{ money(c.counted_cash) }}
                        </td>
                        <td
                            class="px-4 py-2.5 text-right font-semibold tabular-nums"
                            :class="tone(c.difference)"
                        >
                            {{ money(c.difference) }}
                        </td>
                        <td class="px-4 py-2.5 text-right tabular-nums">
                            {{ money(c.handed_over) }}
                        </td>
                        <td class="px-4 py-2.5 text-right tabular-nums">
                            {{ money(c.closing_float) }}
                        </td>
                        <td class="px-4 py-2.5 text-muted-foreground">
                            {{ c.by ?? '—' }}
                        </td>
                    </tr>
                    <tr v-if="!closings.data.length">
                        <td
                            colspan="7"
                            class="px-4 py-12 text-center text-muted-foreground"
                        >
                            {{ t('No days closed yet.') }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <Pagination :links="closings.links" :last-page="closings.last_page" />
    </div>
</template>
