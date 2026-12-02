<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { Upload } from '@lucide/vue';
import { computed, ref } from 'vue';
import GstHeader from '@/components/gst/GstHeader.vue';
import type { GstInfo, GstPeriod } from '@/components/gst/GstHeader.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { useTrans } from '@/composables/useTrans';
import { formatDate, formatMoney } from '@/lib/format';
import { gstr2b, index, itc, purchaseCredit } from '@/routes/gst';
import { show as showPurchase } from '@/routes/purchases';

type Status =
    | 'matched'
    | 'differs'
    | 'only_2b'
    | 'only_books'
    | 'no_gstin'
    | 'note';
type Row = {
    status: Status;
    supplier: string;
    gstin: string;
    doc_type: 'I' | 'C' | 'D';
    number: string;
    date: string | null;
    taxable: string;
    tax_2b: string | null;
    tax_books: string | null;
    itc_available: boolean;
    reason: string | null;
    purchase_id: string | null;
    purchase_number: string | null;
    no_itc: boolean;
};
type Unpaid = {
    purchase_id: string;
    number: string | null;
    supplier: string;
    invoice_no: string;
    date: string;
    days: number;
    overdue: boolean;
    unpaid: string;
    credit_at_risk: string;
};

const props = defineProps<{
    gst: GstInfo;
    period: GstPeriod;
    periods: { month: string; label: string }[];
    canEdit: boolean;
    uploaded: { period: string; rows: number; at: string | null }[];
    missingPeriods: string[];
    rows: Row[];
    rowCount: number;
    counts: Record<Status, number>;
    credit: {
        source: '2b' | 'books';
        igst: string;
        cgst: string;
        sgst: string;
        total: string;
        not_claimed: string;
    };
    unpaid: Unpaid[];
    warnDays: number;
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'GST filing', href: index() },
            { title: 'Input credit', href: itc() },
        ],
    },
});

const { t, locale } = useTrans();
const money = (v: string | null) =>
    v === null ? '' : formatMoney(v, locale.value, false);

const statuses: { key: Status; label: string; help: string; tone: string }[] = [
    {
        key: 'matched',
        label: 'Matched',
        help: 'In GSTR-2B and in your purchases, and the tax agrees. Nothing to do.',
        tone: 'text-emerald-700 dark:text-emerald-400',
    },
    {
        key: 'differs',
        label: 'Tax differs',
        help: 'In both, but the tax is not the same. Check the purchase entry against the supplier bill; if the supplier reported it wrongly, ask them to correct it.',
        tone: 'text-amber-700 dark:text-amber-400',
    },
    {
        key: 'only_books',
        label: 'Not in GSTR-2B',
        help: 'You entered the purchase but the supplier has not reported the bill. You cannot claim this credit yet: ask the supplier to file it.',
        tone: 'text-destructive',
    },
    {
        key: 'only_2b',
        label: 'Not in purchases',
        help: 'The supplier reported a bill that is not in your purchases. Enter the purchase if the goods came; if it is not yours, reject it on the GST portal.',
        tone: 'text-amber-700 dark:text-amber-400',
    },
    {
        key: 'no_gstin',
        label: 'Supplier has no GSTIN',
        help: 'The purchase has GST but the supplier has no GSTIN in Kallaa, so no credit can be claimed. Add the GSTIN under Suppliers if they have one.',
        tone: 'text-destructive',
    },
    {
        key: 'note',
        label: 'Credit / debit note',
        help: 'A credit note from the supplier lowers your credit; a debit note raises it.',
        tone: 'text-muted-foreground',
    },
];
const filter = ref<Status | 'all'>('all');
const shown = computed(() =>
    filter.value === 'all'
        ? props.rows
        : props.rows.filter((r) => r.status === filter.value),
);
const statusOf = (key: Status) => statuses.find((s) => s.key === key)!;

const form = useForm<{ file: File | null }>({ file: null });
function pick(event: Event): void {
    form.file = (event.target as HTMLInputElement).files?.[0] ?? null;
}
function upload(): void {
    form.post(gstr2b().url, { forceFormData: true, preserveScroll: true });
}

function setCredit(row: Row, noItc: boolean): void {
    if (!row.purchase_id) return;
    router.post(
        purchaseCredit(row.purchase_id).url,
        { no_itc: noItc },
        { preserveScroll: true },
    );
}

const monthLabel = (month: string) =>
    new Date(`${month}-01T00:00:00`).toLocaleDateString(
        locale.value === 'ta' ? 'ta-IN' : 'en-IN',
        { month: 'long', year: 'numeric' },
    );
</script>

<template>
    <Head :title="t('Input credit')" />

    <div class="mx-auto flex w-full max-w-7xl flex-col gap-4 p-4 md:p-6">
        <GstHeader
            :gst="gst"
            :period="period"
            :periods="periods"
            current="itc"
        />

        <section class="rounded-xl border bg-card p-4 shadow-xs">
            <h2 class="font-bold">
                {{ t('Load GSTR-2B from the GST portal') }}
            </h2>
            <p class="mt-1 max-w-3xl text-sm text-muted-foreground">
                {{
                    t(
                        'GSTR-2B is the list of bills your suppliers reported. You can claim input credit only for what is in it. On gst.gov.in open Returns → GSTR-2B, choose the month, press Download and take the JSON file. Then load it here.',
                    )
                }}
            </p>
            <p
                v-for="u in uploaded"
                :key="u.period"
                class="mt-2 text-sm"
                data-test="gstr2b-loaded"
            >
                ✓
                {{
                    t(':month: :count lines loaded.', {
                        month: monthLabel(u.period),
                        count: u.rows,
                    })
                }}
            </p>
            <p
                v-for="m in missingPeriods"
                :key="m"
                class="mt-2 text-sm font-semibold text-amber-700 dark:text-amber-400"
            >
                {{ t(':month: not loaded yet.', { month: monthLabel(m) }) }}
            </p>
            <form
                v-if="canEdit"
                class="mt-3 flex flex-wrap items-center gap-2"
                @submit.prevent="upload"
            >
                <input
                    type="file"
                    accept=".json,application/json"
                    class="text-sm file:mr-3 file:rounded-md file:border file:bg-muted file:px-3 file:py-1.5 file:text-sm"
                    data-test="gstr2b-file"
                    @change="pick"
                />
                <Button
                    type="submit"
                    :disabled="!form.file || form.processing"
                    data-test="gstr2b-upload"
                    ><Upload class="size-4" />{{ t('Load file') }}</Button
                >
                <InputError :message="form.errors.file" />
            </form>
            <p v-else class="mt-3 text-sm text-muted-foreground">
                {{ t('Only the owner can load GSTR-2B.') }}
            </p>
        </section>

        <section class="grid gap-3 sm:grid-cols-4">
            <div
                v-for="[label, value] in [
                    ['IGST', credit.igst],
                    ['CGST', credit.cgst],
                    ['SGST', credit.sgst],
                    ['Total credit', credit.total],
                ]"
                :key="label"
                class="rounded-xl border bg-card p-4 shadow-xs"
            >
                <p class="text-xs text-muted-foreground uppercase">
                    {{ t(label) }}
                </p>
                <p class="text-xl font-extrabold tabular-nums">
                    ₹{{ money(value) }}
                </p>
            </div>
        </section>
        <p class="text-sm text-muted-foreground" data-test="credit-source">
            <template v-if="credit.source === '2b'">
                {{
                    t(
                        'Credit you can claim for this period as GSTR-2B shows it, less the bills you marked "do not claim".',
                    )
                }}
                <template v-if="Number(credit.not_claimed) !== 0">
                    {{
                        t('Left out: ₹:amount.', {
                            amount: money(credit.not_claimed),
                        })
                    }}
                </template>
            </template>
            <template v-else>
                {{
                    t(
                        'GSTR-2B is not loaded, so this is only what your purchase entries say. It can be claimed once the suppliers have reported the bills.',
                    )
                }}
            </template>
        </p>

        <div class="flex flex-wrap gap-1">
            <button
                type="button"
                class="rounded-full border px-3 py-1.5 text-sm"
                :class="
                    filter === 'all'
                        ? 'border-primary bg-primary/10 font-semibold text-primary'
                        : ''
                "
                @click="filter = 'all'"
            >
                {{ t('All') }} ({{ rowCount }})
            </button>
            <button
                v-for="s in statuses.filter((x) => counts[x.key] > 0)"
                :key="s.key"
                type="button"
                class="rounded-full border px-3 py-1.5 text-sm"
                :class="
                    filter === s.key
                        ? 'border-primary bg-primary/10 font-semibold text-primary'
                        : ''
                "
                :data-test="`itc-filter-${s.key}`"
                @click="filter = s.key"
            >
                {{ t(s.label) }} ({{ counts[s.key] }})
            </button>
        </div>
        <p
            v-if="filter !== 'all'"
            class="rounded-lg border bg-muted/40 px-4 py-3 text-sm"
        >
            {{ t(statusOf(filter).help) }}
        </p>

        <div class="overflow-x-auto rounded-xl border bg-card shadow-xs">
            <table class="w-full min-w-[820px] text-sm" data-test="itc-table">
                <thead
                    class="bg-muted/60 text-left text-xs tracking-wide text-muted-foreground uppercase"
                >
                    <tr>
                        <th class="px-3 py-3">{{ t('Status') }}</th>
                        <th class="px-3 py-3">{{ t('Supplier') }}</th>
                        <th class="px-3 py-3">{{ t('Bill') }}</th>
                        <th class="px-3 py-3 text-right">
                            {{ t('Taxable') }}
                        </th>
                        <th class="px-3 py-3 text-right">
                            {{ t('Tax in GSTR-2B') }}
                        </th>
                        <th class="px-3 py-3 text-right">
                            {{ t('Tax in purchases') }}
                        </th>
                        <th class="px-3 py-3">{{ t('Credit') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <tr v-for="(r, i) in shown" :key="i">
                        <td
                            class="px-3 py-2 font-semibold whitespace-nowrap"
                            :class="statusOf(r.status).tone"
                        >
                            {{ t(statusOf(r.status).label) }}
                        </td>
                        <td class="px-3 py-2">
                            {{ r.supplier }}
                            <div class="text-xs text-muted-foreground">
                                {{ r.gstin }}
                            </div>
                        </td>
                        <td class="px-3 py-2">
                            {{ r.number }}
                            <span
                                v-if="r.doc_type !== 'I'"
                                class="text-xs text-muted-foreground"
                            >
                                ({{
                                    t(
                                        r.doc_type === 'C'
                                            ? 'Credit note'
                                            : 'Debit note',
                                    )
                                }})
                            </span>
                            <div class="text-xs text-muted-foreground">
                                {{ r.date ? formatDate(r.date, locale) : '' }}
                                <a
                                    v-if="r.purchase_id && r.purchase_number"
                                    :href="showPurchase(r.purchase_id).url"
                                    class="underline"
                                    >· {{ r.purchase_number }}</a
                                >
                            </div>
                        </td>
                        <td class="px-3 py-2 text-right tabular-nums">
                            {{ money(r.taxable) }}
                        </td>
                        <td class="px-3 py-2 text-right tabular-nums">
                            {{ money(r.tax_2b) }}
                        </td>
                        <td class="px-3 py-2 text-right tabular-nums">
                            {{ money(r.tax_books) }}
                        </td>
                        <td class="px-3 py-2">
                            <template v-if="r.tax_2b === null">
                                <span class="text-muted-foreground">{{
                                    t('Not yet')
                                }}</span>
                            </template>
                            <template v-else-if="!r.itc_available">
                                <span class="text-destructive">{{
                                    t('Not allowed')
                                }}</span>
                                <div
                                    v-if="r.reason"
                                    class="text-xs text-muted-foreground"
                                >
                                    {{ r.reason }}
                                </div>
                            </template>
                            <template v-else>
                                {{ t(r.no_itc ? 'Not claimed' : 'Claim') }}
                                <button
                                    v-if="canEdit && r.purchase_id"
                                    type="button"
                                    class="ml-1 text-xs text-primary underline"
                                    data-test="itc-toggle"
                                    @click="setCredit(r, !r.no_itc)"
                                >
                                    {{
                                        t(
                                            r.no_itc
                                                ? 'Claim it'
                                                : 'Do not claim',
                                        )
                                    }}
                                </button>
                            </template>
                        </td>
                    </tr>
                    <tr v-if="!shown.length">
                        <td
                            colspan="7"
                            class="px-4 py-10 text-center text-muted-foreground"
                        >
                            {{ t('Nothing here for this period.') }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <p
            v-if="rowCount > rows.length"
            class="text-sm font-semibold text-destructive"
        >
            {{
                t(
                    'Only the first :shown of :count lines are shown. The downloads have all of them.',
                    { shown: rows.length, count: rowCount },
                )
            }}
        </p>

        <section v-if="unpaid.length" class="flex flex-col gap-2">
            <h2 class="font-bold">
                {{ t('Supplier bills unpaid for a long time') }}
            </h2>
            <p class="max-w-3xl text-sm text-muted-foreground">
                {{
                    t(
                        'If a supplier is not paid within 180 days of the bill date, the credit taken on the unpaid part must be paid back with interest. It can be claimed again after you pay. Bills :days days old or more are listed.',
                        { days: warnDays },
                    )
                }}
            </p>
            <div class="overflow-x-auto rounded-xl border bg-card shadow-xs">
                <table class="w-full min-w-[640px] text-sm" data-test="unpaid">
                    <thead
                        class="bg-muted/60 text-left text-xs tracking-wide text-muted-foreground uppercase"
                    >
                        <tr>
                            <th class="px-3 py-3">{{ t('Supplier') }}</th>
                            <th class="px-3 py-3">{{ t('Bill') }}</th>
                            <th class="px-3 py-3 text-right">
                                {{ t('Days') }}
                            </th>
                            <th class="px-3 py-3 text-right">
                                {{ t('Unpaid') }}
                            </th>
                            <th class="px-3 py-3 text-right">
                                {{ t('Credit to pay back') }}
                            </th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr v-for="u in unpaid" :key="u.purchase_id">
                            <td class="px-3 py-2">{{ u.supplier }}</td>
                            <td class="px-3 py-2">
                                <a
                                    :href="showPurchase(u.purchase_id).url"
                                    class="underline"
                                    >{{ u.invoice_no || u.number }}</a
                                >
                                <div class="text-xs text-muted-foreground">
                                    {{ formatDate(u.date, locale) }}
                                </div>
                            </td>
                            <td
                                class="px-3 py-2 text-right font-semibold tabular-nums"
                                :class="
                                    u.overdue
                                        ? 'text-destructive'
                                        : 'text-amber-700 dark:text-amber-400'
                                "
                            >
                                {{ u.days }}
                            </td>
                            <td class="px-3 py-2 text-right tabular-nums">
                                {{ money(u.unpaid) }}
                            </td>
                            <td class="px-3 py-2 text-right tabular-nums">
                                {{ money(u.credit_at_risk) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</template>
