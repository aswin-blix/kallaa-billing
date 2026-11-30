<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { ArrowDown, Factory, X } from '@lucide/vue';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import ProductPicker from '@/components/ProductPicker.vue';
import type { PickedProduct } from '@/components/ProductPicker.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTrans } from '@/composables/useTrans';
import { formatQuantity } from '@/lib/format';
import { create, index, store } from '@/routes/processing';

type Line = { product: PickedProduct; qty: string };

const props = defineProps<{ maxLines: number }>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Processing / yield', href: index() },
            { title: 'New processing', href: create() },
        ],
    },
});

const { t } = useTrans();
const inputs = ref<Line[]>([]);
const outputs = ref<Line[]>([]);
const form = useForm({
    processed_on: new Date().toLocaleDateString('en-CA'),
    notes: '',
});
const errors = computed(() => form.errors as Record<string, string>);

function add(list: Line[], product: PickedProduct): void {
    if (!product.track_stock) return;
    if (list.some((l) => l.product.id === product.id)) return;
    if (list.length >= props.maxLines) return;
    list.push({ product, qty: '' });
}

const total = (list: Line[]) =>
    list.reduce((sum, l) => sum + (Number(l.qty) || 0), 0);
const yieldPct = computed(() => {
    const used = total(inputs.value);
    return used > 0 ? (total(outputs.value) / used) * 100 : null;
});

// Same rule as the server: share by sales value, or by quantity when nothing has a price.
const shares = computed(() => {
    const byValue = outputs.value.map(
        (l) => (Number(l.qty) || 0) * Number(l.product.selling_price || 0),
    );
    const weights = byValue.some((w) => w > 0)
        ? byValue
        : outputs.value.map((l) => Number(l.qty) || 0);
    const sum = weights.reduce((a, b) => a + b, 0);
    return weights.map((w) => (sum > 0 ? (w / sum) * 100 : 0));
});

const ready = computed(
    () =>
        inputs.value.some((l) => Number(l.qty) > 0) &&
        outputs.value.some((l) => Number(l.qty) > 0),
);

function save(): void {
    const lines = (list: Line[]) =>
        list
            .filter((l) => Number(l.qty) > 0)
            .map((l) => ({ product_id: l.product.id, qty: l.qty }));
    form.transform((data) => ({
        ...data,
        inputs: lines(inputs.value),
        outputs: lines(outputs.value),
    })).post(store().url, { preserveScroll: true });
}

function lineError(side: 'inputs' | 'outputs', i: number): string | undefined {
    return (
        errors.value[`${side}.${i}.qty`] ??
        errors.value[`${side}.${i}.product_id`]
    );
}
</script>

<template>
    <Head :title="t('New processing')" />

    <div class="mx-auto flex w-full max-w-4xl flex-col gap-5 p-4 pb-28 md:p-6">
        <header>
            <h1
                class="flex items-center gap-2 text-2xl font-extrabold tracking-tight"
            >
                <Factory class="size-6 text-primary" />{{ t('New processing') }}
            </h1>
            <p class="text-sm text-muted-foreground">
                {{
                    t(
                        'Turn raw items into finished ones, like whole chicken into curry cut, or a rice bag into 1 kg packs. The cost of what you use is shared over what you make by selling value.',
                    )
                }}
            </p>
        </header>

        <div class="grid w-44 gap-1.5">
            <Label for="processed-on">{{ t('Date') }}</Label>
            <Input id="processed-on" v-model="form.processed_on" type="date" />
            <InputError :message="form.errors.processed_on" />
        </div>

        <template v-for="side in ['inputs', 'outputs'] as const" :key="side">
            <ArrowDown
                v-if="side === 'outputs'"
                class="mx-auto size-6 text-muted-foreground"
            />
            <section class="rounded-xl border bg-card shadow-xs">
                <div
                    class="flex flex-wrap items-center gap-3 border-b px-4 py-3"
                >
                    <h2 class="font-bold">
                        {{
                            side === 'inputs'
                                ? t('Used (goes out of stock)')
                                : t('Made (comes into stock)')
                        }}
                    </h2>
                    <div class="ml-auto min-w-60 flex-1 sm:max-w-sm">
                        <ProductPicker
                            :placeholder="t('Scan or search a product to add')"
                            @pick="
                                (p) =>
                                    add(side === 'inputs' ? inputs : outputs, p)
                            "
                        />
                    </div>
                </div>
                <InputError class="px-4 pt-2" :message="errors[side]" />
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <tbody class="divide-y">
                            <tr
                                v-for="(l, i) in side === 'inputs'
                                    ? inputs
                                    : outputs"
                                :key="l.product.id"
                            >
                                <td class="px-4 py-2">
                                    <p class="font-semibold">
                                        {{ l.product.name }}
                                    </p>
                                    <p class="text-xs text-muted-foreground">
                                        {{ l.product.code }} ·
                                        {{ t('In stock') }}
                                        {{
                                            formatQuantity(
                                                l.product.stock ?? 0,
                                                l.product.decimals,
                                            )
                                        }}
                                        {{ l.product.unit }}
                                    </p>
                                    <p
                                        v-if="lineError(side, i)"
                                        class="text-xs text-destructive"
                                    >
                                        {{ lineError(side, i) }}
                                    </p>
                                </td>
                                <td
                                    v-if="side === 'outputs'"
                                    class="w-28 px-2 py-2 text-right text-xs text-muted-foreground tabular-nums"
                                >
                                    {{ t('Cost share') }}
                                    <b class="block text-sm text-foreground"
                                        >{{ (shares[i] ?? 0).toFixed(1) }}%</b
                                    >
                                </td>
                                <td class="w-44 px-4 py-2">
                                    <div class="flex items-center gap-1.5">
                                        <Input
                                            v-model="l.qty"
                                            inputmode="decimal"
                                            class="text-right tabular-nums"
                                            :aria-label="t('Quantity')"
                                            :data-test="`${side}-qty`"
                                        />
                                        <span
                                            class="w-8 text-xs text-muted-foreground"
                                            >{{ l.product.unit }}</span
                                        >
                                    </div>
                                </td>
                                <td class="w-10 pr-2">
                                    <Button
                                        variant="ghost"
                                        size="icon"
                                        class="size-8 text-muted-foreground"
                                        :aria-label="t('Remove')"
                                        @click="
                                            (side === 'inputs'
                                                ? inputs
                                                : outputs
                                            ).splice(i, 1)
                                        "
                                        ><X class="size-4"
                                    /></Button>
                                </td>
                            </tr>
                            <tr
                                v-if="
                                    !(side === 'inputs' ? inputs : outputs)
                                        .length
                                "
                            >
                                <td
                                    colspan="4"
                                    class="px-4 py-8 text-center text-muted-foreground"
                                >
                                    {{ t('No products added yet.') }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </template>

        <div class="grid max-w-xl gap-1.5">
            <Label for="notes">{{ t('Notes') }}</Label>
            <Input id="notes" v-model="form.notes" />
        </div>
    </div>

    <div
        class="sticky bottom-16 z-20 border-t bg-background/95 px-4 py-3 backdrop-blur md:bottom-0 md:px-6"
    >
        <div
            class="mx-auto flex max-w-4xl flex-wrap items-center justify-end gap-3"
        >
            <span class="mr-auto text-sm text-muted-foreground">
                {{ t('Yield') }}
                <b class="text-foreground tabular-nums">{{
                    yieldPct === null ? '—' : `${yieldPct.toFixed(1)}%`
                }}</b>
            </span>
            <Button
                :disabled="form.processing || !ready"
                data-test="save-processing"
                @click="save"
                >{{ t('Save processing') }}</Button
            >
        </div>
    </div>
</template>
