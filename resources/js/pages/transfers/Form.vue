<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { ArrowLeftRight, X } from '@lucide/vue';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import ProductPicker from '@/components/ProductPicker.vue';
import type { PickedProduct } from '@/components/ProductPicker.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTrans } from '@/composables/useTrans';
import { formatQuantity } from '@/lib/format';
import { create, index, store } from '@/routes/transfers';

type Line = { product: PickedProduct; qty: string };

const props = defineProps<{
    stores: { id: string; name: string; city: string | null }[];
    maxLines: number;
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Transfers', href: index() },
            { title: 'Send stock', href: create() },
        ],
    },
});

const { t } = useTrans();
const lines = ref<Line[]>([]);
const form = useForm({
    to_store_id: props.stores.length === 1 ? (props.stores[0]?.id ?? '') : '',
    sent_on: new Date().toLocaleDateString('en-CA'),
    notes: '',
});
const errors = computed(() => form.errors as Record<string, string>);

function add(product: PickedProduct): void {
    if (!product.track_stock) return;
    if (lines.value.some((l) => l.product.id === product.id)) return;
    if (lines.value.length >= props.maxLines) return;
    lines.value.push({ product, qty: '' });
}

const filled = computed(() => lines.value.filter((l) => Number(l.qty) > 0));

function lineError(i: number): string | undefined {
    const sent = filled.value.indexOf(lines.value[i] as Line);
    if (sent < 0) return undefined;
    return (
        errors.value[`lines.${sent}.qty`] ??
        errors.value[`lines.${sent}.product_id`]
    );
}

function save(): void {
    form.transform((data) => ({
        ...data,
        lines: filled.value.map((l) => ({
            product_id: l.product.id,
            qty: l.qty,
        })),
    })).post(store().url, { preserveScroll: true });
}
</script>

<template>
    <Head :title="t('Send stock')" />

    <div class="mx-auto flex w-full max-w-4xl flex-col gap-5 p-4 pb-28 md:p-6">
        <header>
            <h1
                class="flex items-center gap-2 text-2xl font-extrabold tracking-tight"
            >
                <ArrowLeftRight class="size-6 text-primary" />{{
                    t('Send stock')
                }}
            </h1>
            <p class="text-sm text-muted-foreground">
                {{
                    t(
                        'Stock leaves this store now, at its average cost. It is added to the other store when they receive it.',
                    )
                }}
            </p>
        </header>

        <div
            v-if="!stores.length"
            class="rounded-xl border bg-card px-4 py-8 text-center text-muted-foreground"
        >
            {{ t('You need a second store to send stock to.') }}
        </div>

        <template v-else>
            <div class="flex flex-wrap items-end gap-3">
                <div class="grid gap-1.5">
                    <Label for="to-store">{{ t('Send to') }}</Label>
                    <select
                        id="to-store"
                        v-model="form.to_store_id"
                        class="h-9 w-64 rounded-md border border-input bg-card px-3 text-sm"
                        data-test="to-store"
                    >
                        <option value="" disabled>
                            {{ t('Pick a store') }}
                        </option>
                        <option v-for="s in stores" :key="s.id" :value="s.id">
                            {{ s.name
                            }}<template v-if="s.city"> · {{ s.city }}</template>
                        </option>
                    </select>
                    <InputError :message="form.errors.to_store_id" />
                </div>
                <div class="grid gap-1.5">
                    <Label for="sent-on">{{ t('Date') }}</Label>
                    <Input
                        id="sent-on"
                        v-model="form.sent_on"
                        type="date"
                        class="w-44"
                    />
                </div>
            </div>

            <section class="rounded-xl border bg-card shadow-xs">
                <div class="border-b px-4 py-3">
                    <ProductPicker
                        :placeholder="t('Scan or search a product to add')"
                        @pick="add"
                    />
                </div>
                <InputError class="px-4 pt-2" :message="errors.lines" />
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <tbody class="divide-y">
                            <tr v-for="(l, i) in lines" :key="l.product.id">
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
                                        v-if="lineError(i)"
                                        class="text-xs text-destructive"
                                    >
                                        {{ lineError(i) }}
                                    </p>
                                </td>
                                <td class="w-44 px-4 py-2">
                                    <div class="flex items-center gap-1.5">
                                        <Input
                                            v-model="l.qty"
                                            inputmode="decimal"
                                            class="text-right tabular-nums"
                                            :aria-label="t('Quantity')"
                                            data-test="transfer-qty"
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
                                        @click="lines.splice(i, 1)"
                                        ><X class="size-4"
                                    /></Button>
                                </td>
                            </tr>
                            <tr v-if="!lines.length">
                                <td
                                    colspan="3"
                                    class="px-4 py-8 text-center text-muted-foreground"
                                >
                                    {{ t('No products added yet.') }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <div class="grid max-w-xl gap-1.5">
                <Label for="notes">{{ t('Notes') }}</Label>
                <Input
                    id="notes"
                    v-model="form.notes"
                    :placeholder="t('e.g. Sent with the van driver')"
                />
            </div>
        </template>
    </div>

    <div
        v-if="stores.length"
        class="sticky bottom-16 z-20 border-t bg-background/95 px-4 py-3 backdrop-blur md:bottom-0 md:px-6"
    >
        <div
            class="mx-auto flex max-w-4xl flex-wrap items-center justify-end gap-3"
        >
            <span class="mr-auto text-sm text-muted-foreground">
                {{ t(':count products', { count: filled.length }) }}
            </span>
            <Button
                :disabled="
                    form.processing || !filled.length || !form.to_store_id
                "
                data-test="send-transfer"
                @click="save"
                >{{ t('Send') }}</Button
            >
        </div>
    </div>
</template>
