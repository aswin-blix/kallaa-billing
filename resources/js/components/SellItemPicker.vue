<script setup lang="ts">
import { Search } from '@lucide/vue';
import { onBeforeUnmount, ref, watch } from 'vue';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/composables/useTrans';
import { formatMoney, formatQuantity } from '@/lib/format';
import type { Batch } from '@/lib/batches';
import { lookup } from '@/routes/billing';

/** An item as the billing lookup gives it (BillingController::present): this store's price and stock. */
export type SellItem = {
    id: string;
    code: string;
    name: string;
    name_ta: string | null;
    composition?: string | null;
    unit: string | null;
    decimals: number;
    price: string;
    mrp: string | null;
    /** Price and MRP are for this many stock units (15 for a strip of 15, decision #108); 1 when missing. */
    price_per?: string;
    /** The pack the price is for ("strip"), when prices are per pack. */
    price_unit?: string | null;
    /** The item's pack ("strip") and its size: a line may be typed in it (decision #111). */
    pack_unit?: string | null;
    pack_size?: string | null;
    gst_rate: string;
    price_includes_tax: boolean;
    track_stock: boolean;
    stock: string;
    /** Phase 12E: the batches that can be sold today, first expiry first. */
    track_batches?: boolean;
    batches?: Batch[];
};

const props = withDefaults(defineProps<{ autofocus?: boolean }>(), {
    autofocus: false,
});
const emit = defineEmits<{ pick: [item: SellItem] }>();

const { t, locale } = useTrans();
const query = ref('');
const results = ref<SellItem[]>([]);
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
        const response = await fetch(lookup.url({ query: { q: term } }), {
            headers: { Accept: 'application/json' },
            signal: controller.signal,
        });
        results.value = ((await response.json()) as { data: SellItem[] }).data;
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
    if (term.trim() === '') {
        open.value = false;
        return;
    }
    timer = setTimeout(() => search(term.trim()), 200);
});

onBeforeUnmount(() => {
    clearTimeout(timer);
    controller?.abort();
});

function choose(item: SellItem | undefined): void {
    if (!item) return;
    emit('pick', item);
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

const label = (p: SellItem) =>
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
            aria-controls="sell-item-list"
            :autofocus="props.autofocus"
            :placeholder="t('Type product name, code or scan barcode')"
            data-test="item-picker"
            @keydown="onKey"
            @focus="results.length && query && (open = true)"
            @blur="onBlur"
        />
        <ul
            v-if="open && query"
            id="sell-item-list"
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
                        >{{ p.code }}
                        <template v-if="p.track_stock">
                            · {{ t('Stock') }}
                            {{ formatQuantity(p.stock, p.decimals) }}
                            {{ p.unit }}</template
                        ></span
                    >
                    <span
                        v-if="p.composition"
                        class="block truncate text-xs text-muted-foreground"
                        >{{ p.composition }}</span
                    >
                </span>
                <span class="shrink-0 font-semibold tabular-nums">{{
                    formatMoney(p.price, locale)
                }}</span>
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
