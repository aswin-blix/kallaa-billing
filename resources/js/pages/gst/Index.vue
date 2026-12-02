<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import {
    CircleAlert,
    CircleCheck,
    Download,
    FileSpreadsheet,
    Package,
    TriangleAlert,
} from '@lucide/vue';
import GstHeader from '@/components/gst/GstHeader.vue';
import type { GstInfo, GstPeriod } from '@/components/gst/GstHeader.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { useTrans } from '@/composables/useTrans';
import { formatMoney } from '@/lib/format';
import { review } from '@/routes/billing';
import { index as einvoicesIndex } from '@/routes/einvoices';
import {
    excel,
    gstr1,
    gstr1Json,
    index,
    itc as itcRoute,
    pack,
    setup,
} from '@/routes/gst';
import { index as mastersIndex } from '@/routes/masters';
import { index as productsIndex } from '@/routes/products';

type Tax = { igst: string; cgst: string; sgst: string; total: string };
type Issue = {
    level: 'error' | 'warn';
    code: string;
    message: string;
    count: number;
    examples: string[];
    fix: 'products' | 'customers' | 'review' | 'einvoices' | null;
};

const props = defineProps<{
    gst: GstInfo;
    period: GstPeriod;
    periods: { month: string; label: string }[];
    canEdit: boolean;
    totals?: {
        invoices: number;
        credit_notes: number;
        taxable: string;
        igst: string;
        cgst: string;
        sgst: string;
        exempt: string;
        tax: string;
    };
    issues?: Issue[];
    gstr3b?: {
        outward: Tax & { taxable: string };
        exempt: string;
        exempt_share: string;
        credit: Tax & { source: '2b' | 'books'; not_claimed: string };
        payable: Tax;
        credit_left: Tax;
    };
    itc?: {
        counts: Record<string, number>;
        missing_periods: string[];
        unpaid: number;
    };
    cmp08?: {
        bills: number;
        turnover: string;
        taxable_turnover: string;
        exempt_turnover: string;
        cgst: string;
        sgst: string;
        tax: string;
    };
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'GST filing', href: index() }] },
});

const { t, locale } = useTrans();
const money = (v: string | null | undefined) =>
    v === null || v === undefined ? '' : formatMoney(v, locale.value, false);
const query = () => ({ query: { month: props.period.month } });

const fixLinks = {
    products: () => productsIndex().url,
    customers: () => mastersIndex('customers').url,
    review: () => review().url,
    einvoices: () => einvoicesIndex().url,
};

const form = useForm({
    gst_scheme: props.gst.scheme,
    gst_filing: props.gst.filing,
    gst_turnover_above_5cr: props.gst.above_5cr,
    einvoice_enabled: props.gst.einvoice_enabled ?? false,
    gst_legal_name: props.gst.legal_name ?? '',
});
function save(): void {
    form.put(setup().url, { preserveScroll: true });
}

const errors = () => (props.issues ?? []).filter((i) => i.level === 'error');
const warnings = () => (props.issues ?? []).filter((i) => i.level === 'warn');
</script>

<template>
    <Head :title="t('GST filing')" />

    <div class="mx-auto flex w-full max-w-5xl flex-col gap-5 p-4 md:p-6">
        <GstHeader
            :gst="gst"
            :period="period"
            :periods="periods"
            current="index"
        />

        <!-- No GSTIN -->
        <section
            v-if="gst.status === 'unregistered'"
            class="rounded-xl border bg-card p-5 shadow-xs"
            data-test="gst-unregistered"
        >
            <h2 class="font-bold">
                {{ t('This store has no GSTIN') }}
            </h2>
            <p class="mt-1 text-sm text-muted-foreground">
                {{
                    t(
                        'Bills are made as bills of supply without GST, and there is no GST return to file. If the shop is registered for GST, ask Kallaa support to add the GSTIN to the store.',
                    )
                }}
            </p>
        </section>

        <!-- Composition scheme -->
        <section
            v-if="gst.status === 'composition' && cmp08"
            class="flex flex-col gap-3 rounded-xl border bg-card p-5 shadow-xs"
            data-test="gst-cmp08"
        >
            <h2 class="font-bold">
                {{ t('Quarterly statement (CMP-08)') }} · {{ period.label }}
            </h2>
            <p class="text-sm text-muted-foreground">
                {{
                    t(
                        'A composition shop pays 1% of its sales of taxable goods each quarter (half CGST, half SGST), gives bills of supply and cannot claim input credit. Type these figures into CMP-08 on the GST portal by the 18th of the month after the quarter.',
                    )
                }}
            </p>
            <dl class="grid gap-3 sm:grid-cols-3">
                <div
                    v-for="[label, value] in [
                        ['Sales in the quarter', cmp08.turnover],
                        ['Of that, taxable goods', cmp08.taxable_turnover],
                        ['Of that, goods without GST', cmp08.exempt_turnover],
                        ['CGST', cmp08.cgst],
                        ['SGST', cmp08.sgst],
                        ['Tax to pay', cmp08.tax],
                    ]"
                    :key="label"
                    class="rounded-lg border p-3"
                >
                    <dt class="text-xs text-muted-foreground uppercase">
                        {{ t(label) }}
                    </dt>
                    <dd class="text-lg font-extrabold tabular-nums">
                        ₹{{ money(value) }}
                    </dd>
                </div>
            </dl>
            <p class="text-sm text-muted-foreground">
                {{
                    t(
                        '"Taxable goods" are products with a GST rate above 0% in your product list today. Purchases from unregistered suppliers that need reverse-charge tax are not included.',
                    )
                }}
            </p>
        </section>

        <template v-if="gst.status === 'regular' && totals && gstr3b && itc">
            <!-- 1. Fix first -->
            <section
                class="flex flex-col gap-3 rounded-xl border bg-card p-5 shadow-xs"
                data-test="gst-issues"
            >
                <h2 class="font-bold">{{ t('1. Check before filing') }}</h2>
                <p
                    v-if="!errors().length && !warnings().length"
                    class="flex items-center gap-2 text-sm font-semibold text-emerald-700 dark:text-emerald-400"
                >
                    <CircleCheck class="size-4" />
                    {{ t('Nothing to fix for this period.') }}
                </p>
                <ul class="flex flex-col gap-2">
                    <li
                        v-for="issue in [...errors(), ...warnings()]"
                        :key="issue.code"
                        class="flex gap-3 rounded-lg border px-3 py-2 text-sm"
                        :class="
                            issue.level === 'error'
                                ? 'border-destructive/30 bg-destructive/5'
                                : 'border-amber-500/30 bg-amber-500/5'
                        "
                        :data-test="`gst-issue-${issue.code}`"
                    >
                        <component
                            :is="
                                issue.level === 'error'
                                    ? CircleAlert
                                    : TriangleAlert
                            "
                            class="mt-0.5 size-4 shrink-0"
                            :class="
                                issue.level === 'error'
                                    ? 'text-destructive'
                                    : 'text-amber-600'
                            "
                        />
                        <div>
                            <p>
                                {{ t(issue.message) }}
                                <span
                                    v-if="issue.count > 1"
                                    class="font-semibold"
                                    >({{ issue.count }})</span
                                >
                            </p>
                            <p
                                v-if="issue.examples.length"
                                class="text-xs text-muted-foreground"
                            >
                                {{ issue.examples.join(', ') }}
                            </p>
                            <Link
                                v-if="issue.fix"
                                :href="fixLinks[issue.fix]()"
                                class="text-xs font-semibold text-primary underline"
                                >{{ t('Open to fix') }}</Link
                            >
                        </div>
                    </li>
                </ul>
            </section>

            <!-- 2. GSTR-1 -->
            <section
                class="flex flex-col gap-3 rounded-xl border bg-card p-5 shadow-xs"
                data-test="gst-gstr1"
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="font-bold">
                        {{ t('2. Sales return (GSTR-1)') }}
                    </h2>
                    <div class="flex flex-wrap gap-2">
                        <Button as-child size="sm" data-test="gstr1-json">
                            <a :href="gstr1Json(query()).url"
                                ><Download class="size-4" />{{
                                    t('File for the GST portal')
                                }}</a
                            >
                        </Button>
                        <Button variant="outline" size="sm" as-child>
                            <Link :href="gstr1(query())">{{
                                t('See the tables')
                            }}</Link>
                        </Button>
                    </div>
                </div>
                <dl class="grid gap-3 sm:grid-cols-4">
                    <div class="rounded-lg border p-3">
                        <dt class="text-xs text-muted-foreground uppercase">
                            {{ t('Tax invoices') }}
                        </dt>
                        <dd class="text-lg font-extrabold tabular-nums">
                            {{ totals.invoices }}
                        </dd>
                    </div>
                    <div
                        v-for="[label, value] in [
                            ['Taxable sales', totals.taxable],
                            ['GST on sales', totals.tax],
                            ['Sales without GST', totals.exempt],
                        ]"
                        :key="label"
                        class="rounded-lg border p-3"
                    >
                        <dt class="text-xs text-muted-foreground uppercase">
                            {{ t(label) }}
                        </dt>
                        <dd class="text-lg font-extrabold tabular-nums">
                            ₹{{ money(value) }}
                        </dd>
                    </div>
                </dl>
                <p class="text-sm text-muted-foreground">
                    {{
                        t(
                            'On gst.gov.in open Returns → GSTR-1 → Prepare offline, upload the file, check the summary and file. The portal checks the file and shows an error report if it does not accept something.',
                        )
                    }}
                    <template v-if="totals.credit_notes > 0">
                        {{
                            t(
                                ':count credit notes of this period are included.',
                                { count: totals.credit_notes },
                            )
                        }}
                    </template>
                </p>
            </section>

            <!-- 3. Input credit -->
            <section
                class="flex flex-col gap-3 rounded-xl border bg-card p-5 shadow-xs"
                data-test="gst-itc"
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2 class="font-bold">{{ t('3. Input credit') }}</h2>
                    <Button variant="outline" size="sm" as-child>
                        <Link :href="itcRoute(query())">{{
                            t('Match with GSTR-2B')
                        }}</Link>
                    </Button>
                </div>
                <p
                    v-if="itc.missing_periods.length"
                    class="text-sm font-semibold text-amber-700 dark:text-amber-400"
                >
                    {{
                        t(
                            'GSTR-2B is not loaded for this period. Load it to see the credit you can really claim.',
                        )
                    }}
                </p>
                <p v-else class="text-sm">
                    {{
                        t(
                            ':matched matched, :differs with different tax, :missing not reported by suppliers, :extra not in your purchases.',
                            {
                                matched: itc.counts.matched ?? 0,
                                differs: itc.counts.differs ?? 0,
                                missing: itc.counts.only_books ?? 0,
                                extra: itc.counts.only_2b ?? 0,
                            },
                        )
                    }}
                </p>
                <p v-if="itc.unpaid > 0" class="text-sm text-destructive">
                    {{
                        t(
                            ':count supplier bills are unpaid for close to 180 days or more: credit on them may have to be paid back.',
                            { count: itc.unpaid },
                        )
                    }}
                </p>
            </section>

            <!-- 4. GSTR-3B -->
            <section
                class="flex flex-col gap-3 rounded-xl border bg-card p-5 shadow-xs"
                data-test="gst-gstr3b"
            >
                <h2 class="font-bold">
                    {{ t('4. Summary return and payment (GSTR-3B)') }}
                </h2>
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[560px] text-sm">
                        <thead
                            class="text-left text-xs text-muted-foreground uppercase"
                        >
                            <tr>
                                <th class="py-2 pr-3"></th>
                                <th class="px-3 py-2 text-right">IGST</th>
                                <th class="px-3 py-2 text-right">CGST</th>
                                <th class="px-3 py-2 text-right">SGST</th>
                                <th class="py-2 pl-3 text-right">
                                    {{ t('Total') }}
                                </th>
                            </tr>
                        </thead>
                        <tbody class="divide-y tabular-nums">
                            <tr>
                                <td class="py-2 pr-3">
                                    {{ t('Tax on sales') }}
                                    <span class="text-xs text-muted-foreground"
                                        >3.1(a) ·
                                        {{
                                            t('taxable ₹:amount', {
                                                amount: money(
                                                    gstr3b.outward.taxable,
                                                ),
                                            })
                                        }}</span
                                    >
                                </td>
                                <td class="px-3 py-2 text-right">
                                    {{ money(gstr3b.outward.igst) }}
                                </td>
                                <td class="px-3 py-2 text-right">
                                    {{ money(gstr3b.outward.cgst) }}
                                </td>
                                <td class="px-3 py-2 text-right">
                                    {{ money(gstr3b.outward.sgst) }}
                                </td>
                                <td class="py-2 pl-3 text-right">
                                    {{ money(gstr3b.outward.total) }}
                                </td>
                            </tr>
                            <tr>
                                <td class="py-2 pr-3">
                                    {{ t('Less: input credit') }}
                                    <span class="text-xs text-muted-foreground"
                                        >4(A)(5) ·
                                        {{
                                            t(
                                                gstr3b.credit.source === '2b'
                                                    ? 'as per GSTR-2B'
                                                    : 'as per purchase entries, GSTR-2B not loaded',
                                            )
                                        }}</span
                                    >
                                </td>
                                <td class="px-3 py-2 text-right">
                                    {{ money(gstr3b.credit.igst) }}
                                </td>
                                <td class="px-3 py-2 text-right">
                                    {{ money(gstr3b.credit.cgst) }}
                                </td>
                                <td class="px-3 py-2 text-right">
                                    {{ money(gstr3b.credit.sgst) }}
                                </td>
                                <td class="py-2 pl-3 text-right">
                                    {{ money(gstr3b.credit.total) }}
                                </td>
                            </tr>
                            <tr class="font-extrabold" data-test="gst-payable">
                                <td class="py-2 pr-3">
                                    {{ t('Tax to pay') }}
                                    <span
                                        class="text-xs font-normal text-muted-foreground"
                                        >6.1</span
                                    >
                                </td>
                                <td class="px-3 py-2 text-right">
                                    {{ money(gstr3b.payable.igst) }}
                                </td>
                                <td class="px-3 py-2 text-right">
                                    {{ money(gstr3b.payable.cgst) }}
                                </td>
                                <td class="px-3 py-2 text-right">
                                    {{ money(gstr3b.payable.sgst) }}
                                </td>
                                <td class="py-2 pl-3 text-right">
                                    ₹{{ money(gstr3b.payable.total) }}
                                </td>
                            </tr>
                            <tr v-if="Number(gstr3b.credit_left.total) > 0">
                                <td class="py-2 pr-3">
                                    {{ t('Credit left over for next month') }}
                                </td>
                                <td class="px-3 py-2 text-right">
                                    {{ money(gstr3b.credit_left.igst) }}
                                </td>
                                <td class="px-3 py-2 text-right">
                                    {{ money(gstr3b.credit_left.cgst) }}
                                </td>
                                <td class="px-3 py-2 text-right">
                                    {{ money(gstr3b.credit_left.sgst) }}
                                </td>
                                <td class="py-2 pl-3 text-right">
                                    {{ money(gstr3b.credit_left.total) }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <ul
                    class="list-disc space-y-1 pl-5 text-sm text-muted-foreground"
                >
                    <li>
                        {{
                            t(
                                'The portal fills the sales figures of GSTR-3B from GSTR-1 and does not let you change them, so file GSTR-1 first and get it right.',
                            )
                        }}
                    </li>
                    <li>
                        {{
                            t(
                                'This does not include credit already lying in your credit ledger, interest, late fees or reverse-charge tax. The portal adds those.',
                            )
                        }}
                    </li>
                    <li v-if="Number(gstr3b.exempt) > 0">
                        {{
                            t(
                                'Sales without GST are ₹:amount (:share% of sales), shown at 3.1(c). If you claim credit on shared costs such as rent or electricity, that share of it must be reversed. Ask your accountant.',
                                {
                                    amount: money(gstr3b.exempt),
                                    share: gstr3b.exempt_share,
                                },
                            )
                        }}
                    </li>
                </ul>
            </section>

            <!-- Downloads -->
            <section
                class="flex flex-wrap items-center justify-between gap-3 rounded-xl border bg-card p-5 shadow-xs"
            >
                <div>
                    <h2 class="font-bold">{{ t('For your accountant') }}</h2>
                    <p class="text-sm text-muted-foreground">
                        {{
                            t(
                                'One download with every GST table, the portal file, and the sales and purchase registers of the period.',
                            )
                        }}
                    </p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Button as-child data-test="gst-pack">
                        <a :href="pack(query()).url"
                            ><Package class="size-4" />{{
                                t('Accountant pack (.zip)')
                            }}</a
                        >
                    </Button>
                    <Button variant="outline" as-child data-test="gst-excel">
                        <a :href="excel(query()).url"
                            ><FileSpreadsheet class="size-4" />{{
                                t('Excel')
                            }}</a
                        >
                    </Button>
                </div>
            </section>
        </template>

        <!-- Settings -->
        <section
            v-if="gst.status !== 'unregistered'"
            class="rounded-xl border bg-card p-5 shadow-xs"
            data-test="gst-setup"
        >
            <h2 class="font-bold">{{ t('GST settings') }}</h2>
            <p class="mt-1 text-sm text-muted-foreground">
                {{
                    t(
                        'How this GSTIN is registered. These apply to every store under the GSTIN. To change the GSTIN itself, ask Kallaa support.',
                    )
                }}
            </p>
            <form class="mt-4 flex flex-col gap-4" @submit.prevent="save">
                <fieldset class="flex flex-col gap-2" :disabled="!canEdit">
                    <legend class="mb-1 text-sm font-semibold">
                        {{ t('Type of registration') }}
                    </legend>
                    <label class="flex items-start gap-2 text-sm">
                        <input
                            v-model="form.gst_scheme"
                            type="radio"
                            value="regular"
                            class="mt-1 accent-primary"
                            data-test="gst-scheme-regular"
                        />
                        <span
                            ><b>{{ t('Regular') }}</b> —
                            {{
                                t(
                                    'tax invoices with GST, GSTR-1 and GSTR-3B, input credit on purchases.',
                                )
                            }}</span
                        >
                    </label>
                    <label class="flex items-start gap-2 text-sm">
                        <input
                            v-model="form.gst_scheme"
                            type="radio"
                            value="composition"
                            class="mt-1 accent-primary"
                            data-test="gst-scheme-composition"
                        />
                        <span
                            ><b>{{ t('Composition scheme') }}</b> —
                            {{
                                t(
                                    'bills of supply with no GST shown, 1% of sales paid each quarter (CMP-08), no input credit. Only up to ₹1.5 crore turnover.',
                                )
                            }}</span
                        >
                    </label>
                    <InputError :message="form.errors.gst_scheme" />
                </fieldset>

                <fieldset
                    v-if="form.gst_scheme === 'regular'"
                    class="flex flex-col gap-2"
                    :disabled="!canEdit"
                >
                    <legend class="mb-1 text-sm font-semibold">
                        {{ t('GSTR-1 is filed') }}
                    </legend>
                    <label class="flex items-center gap-2 text-sm">
                        <input
                            v-model="form.gst_filing"
                            type="radio"
                            value="monthly"
                            class="accent-primary"
                        />
                        {{ t('Every month') }}
                    </label>
                    <label class="flex items-center gap-2 text-sm">
                        <input
                            v-model="form.gst_filing"
                            type="radio"
                            value="quarterly"
                            class="accent-primary"
                            data-test="gst-filing-quarterly"
                        />
                        {{
                            t(
                                'Every quarter (QRMP, only up to ₹5 crore turnover)',
                            )
                        }}
                    </label>
                    <InputError :message="form.errors.gst_filing" />
                </fieldset>

                <label class="flex items-start gap-2 text-sm">
                    <input
                        v-model="form.gst_turnover_above_5cr"
                        type="checkbox"
                        class="mt-1 size-4 accent-primary"
                        :disabled="!canEdit"
                        data-test="gst-above-5cr"
                    />
                    <span>
                        {{
                            t('Turnover was above ₹5 crore in a financial year')
                        }}
                        <span class="block text-xs text-muted-foreground">{{
                            t(
                                'Then HSN codes need 6 digits instead of 4, and B2B bills need an e-invoice (IRN), which Kallaa does not make yet.',
                            )
                        }}</span>
                    </span>
                </label>

                <fieldset
                    v-if="
                        form.gst_scheme === 'regular' &&
                        form.gst_turnover_above_5cr
                    "
                    class="flex flex-col gap-2 rounded-lg border p-3"
                    :disabled="!canEdit"
                    data-test="gst-einvoice"
                >
                    <label class="flex items-start gap-2 text-sm">
                        <input
                            v-model="form.einvoice_enabled"
                            type="checkbox"
                            class="mt-1 size-4 accent-primary"
                            data-test="gst-einvoice-enabled"
                        />
                        <span>
                            <b>{{ t('E-invoicing (IRN)') }}</b>
                            <span class="block text-xs text-muted-foreground">{{
                                t(
                                    'Bills and credit notes to customers with a GSTIN are registered with the e-invoice portal, and the IRN and QR code are printed on them.',
                                )
                            }}</span>
                        </span>
                    </label>
                    <label class="flex flex-col gap-1 text-sm">
                        <span>{{
                            t('Legal name as on the GST registration')
                        }}</span>
                        <input
                            v-model="form.gst_legal_name"
                            type="text"
                            maxlength="100"
                            class="h-9 rounded-md border border-input bg-card px-3"
                            :placeholder="
                                t('Leave empty if it is the shop name')
                            "
                        />
                        <InputError :message="form.errors.gst_legal_name" />
                    </label>
                    <p
                        v-if="!gst.einvoice_live"
                        class="text-xs font-semibold text-amber-700 dark:text-amber-400"
                    >
                        {{
                            t(
                                'Practice mode: Kallaa is not connected to an e-invoice portal yet. IRNs are worked out here and printed as "practice"; nothing is registered with GST.',
                            )
                        }}
                    </p>
                    <InputError :message="form.errors.einvoice_enabled" />
                </fieldset>

                <div v-if="canEdit">
                    <Button
                        type="submit"
                        :disabled="form.processing"
                        data-test="gst-setup-save"
                        >{{ t('Save') }}</Button
                    >
                </div>
                <p v-else class="text-sm text-muted-foreground">
                    {{ t('Only the owner can change these.') }}
                </p>
            </form>
        </section>
    </div>
</template>
