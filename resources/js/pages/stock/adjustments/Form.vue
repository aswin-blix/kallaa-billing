<script setup lang="ts">
import { Head, router, setLayoutProps, useForm } from '@inertiajs/vue3';
import { ClipboardCheck, Trash2, X } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import ProductPicker from '@/components/ProductPicker.vue';
import type { PickedProduct } from '@/components/ProductPicker.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTrans } from '@/composables/useTrans';
import { expiryText, isExpired } from '@/lib/batches';
import type { HeldBatch } from '@/lib/batches';
import { formatQuantity } from '@/lib/format';
import { reasonLabels } from '@/lib/stock';
import { create, index, store } from '@/routes/stock/adjustments';

type Line = {
    product: PickedProduct;
    /** Phase 12E: a batch-tracked product gets one line per batch the store holds. */
    batch: HeldBatch | null;
    counted_qty: string;
    qty: string;
    reason: string;
};

const props = defineProps<{
    kind: 'count' | 'wastage';
    reasons: string[];
    categories: { id: string; name: string; parent_id: string | null }[];
    category: string | null;
    preload: PickedProduct[];
    maxLines: number;
}>();

const { t } = useTrans();
const isCount = computed(() => props.kind === 'count');
const title = computed(() =>
    isCount.value ? 'New stock count' : 'Record wastage',
);

watch(
    () => props.kind,
    (kind) =>
        setLayoutProps({
            breadcrumbs: [
                {
                    title: kind === 'count' ? 'Stock counts' : 'Wastage',
                    href: index({ query: { kind } }),
                },
                { title: title.value, href: create({ query: { kind } }) },
            ],
        }),
    { immediate: true },
);

const lines = ref<Line[]>([]);
const today = new Date().toLocaleDateString('en-CA');
const lineKey = (l: Line) => `${l.product.id}:${l.batch?.id ?? ''}`;
const form = useForm({
    kind: props.kind,
    adjusted_on: new Date().toLocaleDateString('en-CA'),
    notes: '',
});

function add(product: PickedProduct): void {
    if (!product.track_stock) return;
    if (lines.value.some((l) => l.product.id === product.id)) return;
    const batches: (HeldBatch | null)[] =
        product.track_batches && product.batches?.length
            ? product.batches
            : [null];
    for (const batch of batches) {
        if (lines.value.length >= props.maxLines) return;
        lines.value.push({
            product,
            batch,
            counted_qty: '',
            qty: '',
            // Goods still in date are written off for another reason.
            reason: batch && !isExpired(batch, today) ? 'damaged' : 'expired',
        });
    }
}

/** What the system holds for the line: its batch, or the whole product. */
const held = (l: Line): string =>
    l.batch ? l.batch.qty : (l.product.stock ?? '0');

function remove(i: number): void {
    lines.value.splice(i, 1);
}

// Loading a category for a count adds its products to the list (kept across loads).
const category = ref(props.category ?? '');
watch(category, (id) => {
    if (!id) return;
    router.get(
        create(),
        { kind: props.kind, category: id },
        { preserveState: true, preserveScroll: true, replace: true },
    );
});
watch(
    () => props.preload,
    (products) => products.forEach(add),
    { immediate: true },
);

const typed = computed(() =>
    lines.value.filter((l) =>
        isCount.value ? l.counted_qty.trim() !== '' : Number(l.qty) > 0,
    ),
);

function difference(l: Line): number | null {
    if (l.counted_qty.trim() === '') return null;
    return Number(l.counted_qty) - Number(held(l));
}

const lineErrors = computed(() => {
    const map: Record<number, string> = {};
    const errors = form.errors as Record<string, string>;
    typed.value.forEach((line, sent) => {
        const message = Object.entries(errors).find(([key]) =>
            key.startsWith(`lines.${sent}.`),
        )?.[1];
        if (message) map[lines.value.indexOf(line)] = message;
    });
    return map;
});

function save(): void {
    form.transform((data) => ({
        ...data,
        lines: typed.value.map((l) =>
            isCount.value
                ? {
                      product_id: l.product.id,
                      batch_id: l.batch?.id ?? null,
                      counted_qty: l.counted_qty,
                  }
                : {
                      product_id: l.product.id,
                      batch_id: l.batch?.id ?? null,
                      qty: l.qty,
                      reason: l.reason,
                  },
        ),
    })).post(store().url, { preserveScroll: true });
}
</script>

<template>
    <Head :title="t(title)" />

    <div class="mx-auto flex w-full max-w-5xl flex-col gap-5 p-4 pb-28 md:p-6">
        <header>
            <h1
                class="flex items-center gap-2 text-2xl font-extrabold tracking-tight"
            >
                <ClipboardCheck v-if="isCount" class="size-6 text-primary" />
                <Trash2 v-else class="size-6 text-primary" />
                {{ t(title) }}
            </h1>
            <p class="text-sm text-muted-foreground">
                {{
                    isCount
                        ? t(
                              'Add products or load a whole category, then type what is on the shelf. Leave a line empty to skip it.',
                          )
                        : t(
                              'Add the products taken off the shelf, how many, and why.',
                          )
                }}
            </p>
        </header>

        <div class="flex flex-wrap items-end gap-3">
            <div class="min-w-60 flex-1">
                <ProductPicker
                    :placeholder="t('Scan or search a product to add')"
                    with-batches
                    @pick="add"
                />
            </div>
            <div v-if="isCount" class="grid gap-1.5">
                <Label for="category">{{ t('Load a category') }}</Label>
                <select
                    id="category"
                    v-model="category"
                    class="h-9 w-48 rounded-md border border-input bg-card px-3 text-sm"
                >
                    <option value="">—</option>
                    <option v-for="c in categories" :key="c.id" :value="c.id">
                        {{ c.parent_id ? '— ' : '' }}{{ c.name }}
                    </option>
                </select>
            </div>
            <div class="grid gap-1.5">
                <Label for="adjusted-on">{{
                    isCount ? t('Counted on') : t('Date')
                }}</Label>
                <Input
                    id="adjusted-on"
                    v-model="form.adjusted_on"
                    type="date"
                    class="w-44"
                />
            </div>
        </div>
        <InputError
            :message="
                (form.errors as Record<string, string>).lines ??
                form.errors.adjusted_on
            "
        />

        <div class="overflow-x-auto rounded-xl border bg-card shadow-xs">
            <table class="w-full min-w-[640px] text-sm">
                <thead
                    class="bg-muted/60 text-left text-xs tracking-wide text-muted-foreground uppercase"
                >
                    <tr>
                        <th class="px-4 py-3">{{ t('Product') }}</th>
                        <th class="w-28 px-4 py-3 text-right">
                            {{ t('In stock') }}
                        </th>
                        <template v-if="isCount">
                            <th class="w-40 px-4 py-3 text-right">
                                {{ t('Counted') }}
                            </th>
                            <th class="w-28 px-4 py-3 text-right">
                                {{ t('Difference') }}
                            </th>
                        </template>
                        <template v-else>
                            <th class="w-40 px-4 py-3 text-right">
                                {{ t('Quantity') }}
                            </th>
                            <th class="w-44 px-4 py-3">{{ t('Reason') }}</th>
                        </template>
                        <th class="w-10"></th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <tr v-for="(l, i) in lines" :key="lineKey(l)">
                        <td class="px-4 py-2">
                            <p class="font-semibold">{{ l.product.name }}</p>
                            <p class="text-xs text-muted-foreground">
                                {{ l.product.code }}
                            </p>
                            <p
                                v-if="l.batch"
                                class="flex flex-wrap items-center gap-1.5 text-xs"
                                data-test="line-batch"
                            >
                                <template v-if="l.batch.batch_no">
                                    <span class="font-mono font-semibold">{{
                                        l.batch.batch_no
                                    }}</span>
                                    <span class="text-muted-foreground"
                                        >{{ t('Exp') }}
                                        {{
                                            expiryText(l.batch.expiry_date)
                                        }}</span
                                    >
                                    <span
                                        v-if="isExpired(l.batch, today)"
                                        class="rounded-full bg-destructive/10 px-1.5 font-semibold text-destructive"
                                        >{{ t('Expired') }}</span
                                    >
                                </template>
                                <span v-else class="text-muted-foreground">{{
                                    t('No batch')
                                }}</span>
                            </p>
                            <p
                                v-if="lineErrors[i]"
                                class="text-xs text-destructive"
                            >
                                {{ lineErrors[i] }}
                            </p>
                        </td>
                        <td
                            class="px-4 py-2 text-right text-muted-foreground tabular-nums"
                        >
                            {{ formatQuantity(held(l), l.product.decimals) }}
                            {{ l.product.unit }}
                        </td>
                        <template v-if="isCount">
                            <td class="px-4 py-2">
                                <Input
                                    v-model="l.counted_qty"
                                    inputmode="decimal"
                                    class="text-right tabular-nums"
                                    :aria-label="t('Counted')"
                                    data-test="counted-qty"
                                />
                            </td>
                            <td
                                class="px-4 py-2 text-right font-semibold tabular-nums"
                                :class="
                                    (difference(l) ?? 0) < 0
                                        ? 'text-destructive'
                                        : (difference(l) ?? 0) > 0
                                          ? 'text-primary'
                                          : 'text-muted-foreground'
                                "
                            >
                                <template v-if="difference(l) === null"
                                    >—</template
                                >
                                <template v-else
                                    >{{ (difference(l) ?? 0) > 0 ? '+' : ''
                                    }}{{
                                        formatQuantity(
                                            difference(l) ?? 0,
                                            l.product.decimals,
                                        )
                                    }}</template
                                >
                            </td>
                        </template>
                        <template v-else>
                            <td class="px-4 py-2">
                                <Input
                                    v-model="l.qty"
                                    inputmode="decimal"
                                    class="text-right tabular-nums"
                                    :aria-label="t('Quantity')"
                                    data-test="wastage-qty"
                                />
                            </td>
                            <td class="px-4 py-2">
                                <select
                                    v-model="l.reason"
                                    class="h-9 w-full rounded-md border border-input bg-card px-2 text-sm"
                                    :aria-label="t('Reason')"
                                >
                                    <option
                                        v-for="r in reasons"
                                        :key="r"
                                        :value="r"
                                    >
                                        {{ t(reasonLabels[r] ?? r) }}
                                    </option>
                                </select>
                            </td>
                        </template>
                        <td class="pr-2">
                            <Button
                                variant="ghost"
                                size="icon"
                                class="size-8 text-muted-foreground"
                                :aria-label="t('Remove')"
                                @click="remove(i)"
                                ><X class="size-4"
                            /></Button>
                        </td>
                    </tr>
                    <tr v-if="!lines.length">
                        <td
                            colspan="5"
                            class="px-4 py-12 text-center text-muted-foreground"
                        >
                            {{ t('No products added yet.') }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div class="grid max-w-xl gap-1.5">
            <Label for="notes">{{ t('Notes') }}</Label>
            <Input
                id="notes"
                v-model="form.notes"
                :placeholder="isCount ? t('e.g. Shelf 3, rice and dal') : ''"
            />
        </div>
    </div>

    <div
        class="sticky bottom-16 z-20 border-t bg-background/95 px-4 py-3 backdrop-blur md:bottom-0 md:px-6"
    >
        <div
            class="mx-auto flex max-w-5xl flex-wrap items-center justify-end gap-3"
        >
            <span class="mr-auto text-sm text-muted-foreground">
                {{
                    t(':count of :total lines filled', {
                        count: typed.length,
                        total: lines.length,
                    })
                }}
            </span>
            <Button
                :disabled="form.processing || typed.length === 0"
                data-test="save-adjustment"
                @click="save"
                >{{
                    isCount ? t('Save stock count') : t('Save wastage')
                }}</Button
            >
        </div>
    </div>
</template>
