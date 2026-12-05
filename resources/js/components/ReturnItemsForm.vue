<script setup lang="ts">
/**
 * "Return items" (Phase 12D), for a bill (customer brings items back) or a purchase (goods go back
 * to the supplier). Enter how many came back per line; the screen shows what the credit / debit note
 * comes to, how much comes off what is owed and how much is paid back, exactly as the server will save.
 */
import { Link, useForm } from '@inertiajs/vue3';
import { Minus, Plus, Save } from '@lucide/vue';
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import QtyUnitSwitch from '@/components/QtyUnitSwitch.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/composables/useTrans';
import { formatMoney, formatQuantity } from '@/lib/format';
import { factorOf, inStockUnits, packLabel } from '@/lib/packs';
import type { QtyUnit } from '@/lib/packs';
import { returnable, returnPreview } from '@/lib/returns';

export type ReturnFormLine = {
    id: string;
    name: string;
    name_ta?: string | null;
    note?: string | null;
    /** quantity that carries the line's value */
    base: string;
    /** the most that can come back in all */
    limit: string;
    returned_qty: string;
    line_total: string;
    returned_total: string;
    unit: string | null;
    decimals: number;
    can_restock: boolean;
    /** The pack the line was typed in ("strip") and its size: it can come back in strips too (decision #111). */
    pack_unit?: string | null;
    pack_size?: string | null;
};

const props = defineProps<{
    kind: 'sale' | 'purchase';
    lines: ReturnFormLine[];
    totals: {
        grand_total: string;
        returned_amount: string;
        balance_due: string;
    };
    paymentMethods: { id: string; name: string; kind: string }[];
    submitUrl: string;
    backHref: string;
}>();

const { t, locale } = useTrans();
const money = (v: string | number) => formatMoney(v, locale.value);
const qtyText = (v: string, d: number) =>
    formatQuantity(v, Number(v) % 1 === 0 ? 0 : Math.max(d, 1));

const form = useForm({
    items: props.lines.map((l) => ({
        id: l.id,
        qty: '',
        // In the unit it was sold or bought in.
        unit: (l.pack_size ? 'pack' : 'base') as QtyUnit,
        restock: l.can_restock,
    })),
    refund_method_id:
        props.paymentMethods.find((m) => m.kind === 'cash')?.id ??
        props.paymentMethods[0]?.id ??
        '',
    refund_reference: '',
    reason: '',
});

const left = (l: ReturnFormLine) => returnable(l.limit, l.returned_qty);

/** What is typed on line i, in stock units (strips are counted in tablets, as the server does). */
const stockQty = (i: number): string =>
    inStockUnits(
        form.items[i].qty,
        factorOf(form.items[i].unit, props.lines[i].pack_size),
    );
/** "2 strip + 6 pcs" for a line sold in strips, otherwise "36 pcs". */
const label = (l: ReturnFormLine, qty: string): string =>
    l.pack_size
        ? packLabel(qty, l.pack_size, l.unit, l.pack_unit)
        : `${qtyText(qty, l.decimals)} ${l.unit ?? ''}`.trim();

const preview = computed(() =>
    returnPreview(
        props.lines.map((l, i) => ({
            base: l.base,
            limit: l.limit,
            returned_qty: l.returned_qty,
            line_total: l.line_total,
            returned_total: l.returned_total,
            qty: stockQty(i),
        })),
        props.totals,
        props.kind === 'sale',
    ),
);

const anything = computed(() => form.items.some((i) => Number(i.qty) > 0));

function step(i: number, by: number): void {
    const line = props.lines[i];
    const factor = factorOf(form.items[i].unit, line.pack_size);
    const max = Number(left(line)) / Number(factor ?? 1);
    const next = Math.min(
        max,
        Math.max(0, Number(form.items[i].qty || 0) + by),
    );
    form.items[i].qty = next > 0 ? String(next) : '';
}

function everything(): void {
    props.lines.forEach((l, i) => {
        const max = left(l);
        // Everything that is left, in tablets (it may not be whole strips).
        form.items[i].unit = 'base';
        form.items[i].qty = Number(max) > 0 ? String(Number(max)) : '';
    });
}

const lineError = (i: number): string | undefined =>
    (form.errors as Record<string, string>)[`items.${i}.qty`];

function submit(): void {
    const key = props.kind === 'sale' ? 'sale_item_id' : 'purchase_item_id';
    form.transform((data) => ({
        items: data.items
            .filter((i) => Number(i.qty) > 0)
            .map((i) => ({
                [key]: i.id,
                qty: i.qty,
                unit: i.unit,
                ...(props.kind === 'sale' ? { restock: i.restock } : {}),
            })),
        refund_method_id:
            Number(preview.value.refund) > 0 ? data.refund_method_id : null,
        refund_reference:
            Number(preview.value.refund) > 0
                ? data.refund_reference || null
                : null,
        reason: data.reason || null,
    })).post(props.submitUrl, { preserveScroll: true });
}
</script>

<template>
    <div class="flex flex-col gap-4">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <p class="text-sm text-muted-foreground">
                {{
                    kind === 'sale'
                        ? t('Enter how many of each item came back.')
                        : t(
                              'Enter how many of each item go back to the supplier.',
                          )
                }}
            </p>
            <Button
                variant="outline"
                size="sm"
                data-test="return-everything"
                @click="everything"
                >{{ t('Return everything') }}</Button
            >
        </div>

        <ul class="flex flex-col gap-2">
            <li
                v-for="(line, i) in lines"
                :key="line.id"
                class="rounded-xl border bg-card p-3 shadow-xs"
                :class="Number(left(line)) === 0 ? 'opacity-60' : ''"
                :data-test="`return-line-${i}`"
            >
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="min-w-0 flex-1">
                        <p class="font-semibold">
                            {{
                                locale === 'ta' && line.name_ta
                                    ? line.name_ta
                                    : line.name
                            }}
                        </p>
                        <p class="text-xs text-muted-foreground">
                            {{
                                kind === 'sale'
                                    ? t('Sold :qty', {
                                          qty: label(line, line.limit),
                                      })
                                    : t('Received :qty', {
                                          qty: label(line, line.limit),
                                      })
                            }}
                            <template v-if="Number(line.returned_qty) > 0">
                                ·
                                {{
                                    t(':qty already returned', {
                                        qty: label(line, line.returned_qty),
                                    })
                                }}</template
                            >
                            <template v-if="line.note">
                                · {{ line.note }}</template
                            >
                        </p>
                    </div>
                    <div v-if="Number(left(line)) > 0">
                        <div class="flex items-center gap-1">
                            <Button
                                variant="outline"
                                size="icon"
                                type="button"
                                :aria-label="t('Less')"
                                @click="step(i, -1)"
                                ><Minus class="size-4"
                            /></Button>
                            <Input
                                v-model="form.items[i].qty"
                                inputmode="decimal"
                                class="w-20 text-center tabular-nums"
                                :placeholder="'0'"
                                :aria-label="t('Quantity returned')"
                                :data-test="`return-qty-${i}`"
                            />
                            <Button
                                variant="outline"
                                size="icon"
                                type="button"
                                :aria-label="t('More')"
                                @click="step(i, 1)"
                                ><Plus class="size-4"
                            /></Button>
                        </div>
                        <QtyUnitSwitch
                            v-if="line.pack_size"
                            :id="i"
                            v-model="form.items[i].unit"
                            :pack-unit="line.pack_unit"
                            :unit="line.unit"
                            align="center"
                        />
                    </div>
                    <span v-else class="text-sm text-muted-foreground">{{
                        t('All returned')
                    }}</span>
                </div>
                <div
                    v-if="Number(form.items[i].qty) > 0"
                    class="mt-2 flex flex-wrap items-center justify-between gap-2 text-sm"
                >
                    <label
                        v-if="kind === 'sale' && line.can_restock"
                        class="flex items-center gap-2"
                    >
                        <input
                            v-model="form.items[i].restock"
                            type="checkbox"
                            class="size-4 accent-primary"
                            :data-test="`return-restock-${i}`"
                        />
                        {{ t('Put back in stock') }}
                    </label>
                    <span v-else />
                    <span class="font-semibold tabular-nums">{{
                        money(preview.lines[i])
                    }}</span>
                </div>
                <InputError :message="lineError(i)" />
            </li>
        </ul>
        <InputError :message="form.errors.items" />

        <section
            class="grid gap-3 rounded-xl border bg-card p-4 shadow-xs md:grid-cols-2"
        >
            <dl class="grid content-start gap-2 text-sm">
                <div
                    v-if="Number(preview.roundOff) !== 0"
                    class="flex justify-between"
                >
                    <dt class="text-muted-foreground">{{ t('Round off') }}</dt>
                    <dd class="tabular-nums">{{ money(preview.roundOff) }}</dd>
                </div>
                <div class="flex items-baseline justify-between border-b pb-2">
                    <dt class="font-bold">
                        {{
                            kind === 'sale'
                                ? t('Credit note total')
                                : t('Debit note total')
                        }}
                    </dt>
                    <dd
                        class="text-2xl font-extrabold tabular-nums"
                        data-test="return-total"
                    >
                        {{ money(preview.grand) }}
                    </dd>
                </div>
                <div class="flex justify-between">
                    <dt class="text-muted-foreground">
                        {{
                            kind === 'sale'
                                ? t('Taken off what the customer owes')
                                : t('Taken off what you owe the supplier')
                        }}
                    </dt>
                    <dd class="tabular-nums" data-test="return-due-reduced">
                        {{ money(preview.dueReduced) }}
                    </dd>
                </div>
                <div class="flex justify-between">
                    <dt class="font-semibold">
                        {{
                            kind === 'sale'
                                ? t('Pay back to the customer')
                                : t('The supplier pays back')
                        }}
                    </dt>
                    <dd
                        class="font-bold text-primary tabular-nums"
                        data-test="return-refund"
                    >
                        {{ money(preview.refund) }}
                    </dd>
                </div>
            </dl>

            <div class="flex flex-col gap-3">
                <div
                    v-if="Number(preview.refund) > 0"
                    class="flex flex-col gap-2"
                >
                    <span class="text-sm font-semibold">{{
                        kind === 'sale'
                            ? t('Paid back by')
                            : t('Paid back to you by')
                    }}</span>
                    <div class="flex flex-wrap gap-2">
                        <Button
                            v-for="m in paymentMethods"
                            :key="m.id"
                            type="button"
                            size="sm"
                            :variant="
                                form.refund_method_id === m.id
                                    ? 'default'
                                    : 'outline'
                            "
                            :data-test="`refund-method-${m.kind}`"
                            @click="form.refund_method_id = m.id"
                            >{{ m.name }}</Button
                        >
                    </div>
                    <Input
                        v-if="
                            paymentMethods.find(
                                (m) => m.id === form.refund_method_id,
                            )?.kind !== 'cash'
                        "
                        v-model="form.refund_reference"
                        maxlength="40"
                        :placeholder="t('Reference (UPI ref, cheque no.)')"
                    />
                    <InputError :message="form.errors.refund_method_id" />
                </div>
                <Input
                    v-model="form.reason"
                    maxlength="200"
                    :placeholder="
                        kind === 'sale'
                            ? t('Reason (optional), e.g. damaged, wrong size')
                            : t('Reason (optional), e.g. damaged, expired')
                    "
                    data-test="return-reason"
                />
                <InputError
                    :message="
                        (form.errors as Record<string, string>).sale ??
                        (form.errors as Record<string, string>).purchase
                    "
                />
            </div>
        </section>
    </div>

    <!-- Sticky save bar: above the phone menu. Buttons on the left: pop-up messages appear bottom-right. -->
    <div
        class="sticky bottom-16 z-20 -mx-4 mt-2 border-t bg-background/95 px-4 py-3 backdrop-blur md:bottom-0 md:-mx-6 md:px-6"
    >
        <div class="flex flex-wrap items-center gap-2">
            <Button
                :disabled="form.processing || !anything || preview.tooMany"
                data-test="save-return"
                @click="submit"
                ><Save class="size-4" />{{
                    kind === 'sale'
                        ? t('Save credit note')
                        : t('Save debit note')
                }}</Button
            >
            <Button variant="outline" as-child
                ><Link :href="backHref">{{ t('Back') }}</Link></Button
            >
            <span
                v-if="preview.tooMany"
                class="text-sm font-semibold text-destructive"
                >{{ t('More than can come back.') }}</span
            >
        </div>
    </div>
</template>
