<script setup lang="ts">
import { Search } from '@lucide/vue';
import { onBeforeUnmount, ref, watch } from 'vue';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/composables/useTrans';
import { formatMoney, formatQuantity } from '@/lib/format';
import type { HeldBatch } from '@/lib/batches';
import { lookup } from '@/routes/products';

export type PickedProduct = {
    id: string;
    code: string;
    name: string;
    name_ta: string | null;
    barcode: string | null;
    unit: string | null;
    decimals: number;
    gst_rate: string;
    purchase_price: string;
    selling_price: string;
    mrp: string | null;
    /** Prices are for this many stock units (15 for a strip of 15, decision #108). */
    price_per?: string;
    /** The pack prices are for ("strip"), when prices are per pack. */
    price_unit?: string | null;
    /** The product's pack ("strip") and how many stock units it holds, when it has one (G5c). */
    pack_unit?: string | null;
    pack_size?: string | null;
    track_stock: boolean;
    /** Phase 12E: batch number and expiry are kept for this product. */
    track_batches?: boolean;
    stock?: string;
    /** With `with-batches`: the batches this store holds, expired ones too. */
    batches?: HeldBatch[];
};

const props = withDefaults(
    defineProps<{
        placeholder?: string;
        autofocus?: boolean;
        /** Ask for each product's batches on hand (stock counts, write-offs, transfers). */
        withBatches?: boolean;
    }>(),
    { placeholder: undefined, autofocus: false, withBatches: false },
);
const emit = defineEmits<{ pick: [product: PickedProduct] }>();

const { t, locale } = useTrans();
const query = ref('');
const results = ref<PickedProduct[]>([]);
const open = ref(false);
const active = ref(0);
const loading = ref(false);
let timer: ReturnType<typeof setTimeout> | undefined;
let controller: AbortController | undefined;

async function search(term: string): Promise<void> {
    controller?.abort();
    controller = new AbortController();
    loading.value = true;
    try {
        const params = props.withBatches
            ? { q: term, batches: 1 }
            : { q: term };
        const response = await fetch(lookup.url({ query: params }), {
            headers: { Accept: 'application/json' },
            signal: controller.signal,
        });
        const body = (await response.json()) as { data: PickedProduct[] };
        results.value = body.data;
        active.value = 0;
        open.value = true;
    } catch {
        // aborted or offline: keep the old list
    } finally {
        loading.value = false;
    }
}

watch(query, (term) => {
    clearTimeout(timer);
    timer = setTimeout(() => search(term), 200);
});

onBeforeUnmount(() => {
    clearTimeout(timer);
    controller?.abort();
});

function choose(product: PickedProduct | undefined): void {
    if (!product) return;
    emit('pick', product);
    query.value = '';
    results.value = [];
    open.value = false;
}

function onKey(event: KeyboardEvent): void {
    if (event.key === 'ArrowDown') {
        event.preventDefault();
        active.value = Math.min(active.value + 1, results.value.length - 1);
    } else if (event.key === 'ArrowUp') {
        event.preventDefault();
        active.value = Math.max(active.value - 1, 0);
    } else if (event.key === 'Enter') {
        event.preventDefault();
        choose(results.value[active.value]);
    } else if (event.key === 'Escape') {
        open.value = false;
    }
}

function onBlur(): void {
    setTimeout(() => (open.value = false), 150);
}

const label = (p: PickedProduct) =>
    locale.value === 'ta' && p.name_ta ? p.name_ta : p.name;
</script>

<template>
    <div class="relative">
        <Search
            class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
        />
        <Input
            v-model="query"
            type="search"
            class="pl-9"
            role="combobox"
            :aria-expanded="open"
            aria-controls="product-picker-list"
            :autofocus="props.autofocus"
            :placeholder="
                props.placeholder ??
                t('Type product name, code or scan barcode')
            "
            data-test="product-picker"
            @keydown="onKey"
            @focus="results.length && (open = true)"
            @blur="onBlur"
        />
        <ul
            v-if="open && query"
            id="product-picker-list"
            role="listbox"
            class="absolute z-30 mt-1 max-h-80 w-full overflow-y-auto rounded-lg border bg-popover p-1 shadow-lg"
        >
            <li
                v-for="(p, i) in results"
                :key="p.id"
                role="option"
                :aria-selected="i === active"
                class="flex cursor-pointer items-center justify-between gap-3 rounded-md px-3 py-2 text-sm"
                :class="i === active ? 'bg-accent' : ''"
                @mousedown.prevent="choose(p)"
                @mouseenter="active = i"
            >
                <span class="min-w-0">
                    <span class="block truncate font-semibold">{{
                        label(p)
                    }}</span>
                    <span class="text-xs text-muted-foreground"
                        >{{ p.code }} · {{ t('Stock') }}
                        {{ formatQuantity(p.stock ?? 0, p.decimals) }}
                        {{ p.unit }}</span
                    >
                </span>
                <span
                    class="shrink-0 text-xs text-muted-foreground tabular-nums"
                    >{{ t('Last cost') }}
                    {{ formatMoney(p.purchase_price, locale) }}</span
                >
            </li>
            <li
                v-if="!loading && results.length === 0"
                class="px-3 py-4 text-center text-sm text-muted-foreground"
            >
                {{ t('No matching products.') }}
            </li>
        </ul>
    </div>
</template>
