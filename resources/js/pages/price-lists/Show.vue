<script setup lang="ts">
import { Head, Link, router, setLayoutProps, useForm } from '@inertiajs/vue3';
import { Search, Trash2, X } from '@lucide/vue';
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTrans } from '@/composables/useTrans';
import { formatMoney } from '@/lib/format';
import { listPrice } from '@/lib/priceList';
import { index as customersIndex } from '@/routes/masters';
import {
    destroy,
    index,
    items as saveItemsRoute,
    show,
    update,
} from '@/routes/price-lists';

type Row = {
    id: string;
    code: string;
    name: string;
    name_ta: string | null;
    unit: string | null;
    selling_price: string;
    mrp: string | null;
    rule_price: string;
    fixed_price: string | null;
};

const props = defineProps<{
    list: {
        id: string;
        name: string;
        discount_pct: string;
        is_active: boolean;
        customers: { id: string; name: string; code: string }[];
        customer_count: number;
    };
    rows: {
        data: Row[];
        current_page: number;
        last_page: number;
        total: number;
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    filters: { search: string; fixed: boolean };
}>();

watch(
    () => props.list.name,
    () =>
        setLayoutProps({
            breadcrumbs: [
                { title: 'Price lists', href: index() },
                { title: props.list.name, href: show(props.list.id) },
            ],
        }),
    { immediate: true },
);

const { t, locale } = useTrans();
const money = (v: string | number) => formatMoney(v, locale.value);
const label = (r: Row) =>
    locale.value === 'ta' && r.name_ta ? r.name_ta : r.name;

/* ---------- The list itself ---------- */
const settings = useForm({
    name: props.list.name,
    discount_pct: String(Number(props.list.discount_pct)),
    is_active: props.list.is_active,
});
function saveSettings(): void {
    settings.put(update(props.list.id).url, { preserveScroll: true });
}
const deleteError = ref('');
function remove(): void {
    if (!window.confirm(t('Delete this price list?'))) return;
    router.delete(destroy(props.list.id).url, {
        onError: (e) => (deleteError.value = e.delete ?? ''),
    });
}

/* ---------- Fixed rates ---------- */
/** What the owner typed, by product id; only rows that differ from what is saved are sent. */
const typed = reactive<Record<string, string>>({});
const saved = (r: Row) =>
    r.fixed_price === null ? '' : String(Number(r.fixed_price));
const valueOf = (r: Row) => typed[r.id] ?? saved(r);
const changed = computed(() =>
    props.rows.data.filter(
        (r) => typed[r.id] !== undefined && typed[r.id].trim() !== saved(r),
    ),
);
/** What a customer on this list pays now: the typed rate, or the list's rule. */
const pays = (r: Row) => {
    const v = valueOf(r).trim();
    return listPrice(r.selling_price, settings.discount_pct || '0', v || null);
};

const rates = useForm<{
    items: { product_id: string; price: string | null }[];
}>({ items: [] });
const sent = ref<string[]>([]);
function saveRates(): void {
    sent.value = changed.value.map((r) => r.id);
    rates.items = changed.value.map((r) => ({
        product_id: r.id,
        price: typed[r.id].trim() === '' ? null : typed[r.id].trim(),
    }));
    rates.put(saveItemsRoute(props.list.id).url, {
        preserveScroll: true,
        onSuccess: () => {
            for (const id of sent.value) delete typed[id];
        },
    });
}
const rowError = (r: Row) => {
    const i = sent.value.indexOf(r.id);
    return i === -1
        ? undefined
        : (rates.errors as Record<string, string | undefined>)[
              `items.${i}.price`
          ];
};

/* ---------- Search and pages (asks before dropping unsaved rates) ---------- */
const search = ref(props.filters.search);
const onlyFixed = ref(props.filters.fixed);
let timer: ReturnType<typeof setTimeout> | undefined;
function reload(): void {
    router.get(
        show(props.list.id).url,
        {
            search: search.value || undefined,
            fixed: onlyFixed.value ? 1 : undefined,
        },
        { preserveState: true, preserveScroll: true, replace: true },
    );
}
watch(search, () => {
    clearTimeout(timer);
    timer = setTimeout(reload, 300);
});
watch(onlyFixed, reload);

const stopGuard = router.on('before', (event) => {
    if (
        changed.value.length &&
        event.detail.visit.method === 'get' &&
        !window.confirm(
            t('You have rates that are not saved. Leave without saving?'),
        )
    ) {
        return false;
    }
    if (event.detail.visit.method === 'get') {
        for (const id of Object.keys(typed)) delete typed[id];
    }
});
onBeforeUnmount(() => stopGuard());
</script>

<template>
    <Head :title="list.name" />

    <div class="mx-auto flex w-full max-w-4xl flex-col gap-5 p-4 pb-24 md:p-6">
        <form
            class="grid gap-3 rounded-xl border bg-card p-4 shadow-xs sm:grid-cols-[1fr_12rem] sm:items-end"
            @submit.prevent="saveSettings"
        >
            <div class="grid gap-1.5">
                <Label for="list-name">{{ t('Name') }}</Label>
                <Input id="list-name" v-model="settings.name" maxlength="60" />
                <InputError :message="settings.errors.name" />
            </div>
            <div class="grid gap-1.5">
                <Label for="list-pct">{{ t('% below selling price') }}</Label>
                <Input
                    id="list-pct"
                    v-model="settings.discount_pct"
                    type="number"
                    inputmode="decimal"
                    min="0"
                    max="90"
                    step="0.01"
                    data-test="price-list-pct"
                />
                <InputError :message="settings.errors.discount_pct" />
            </div>
            <p class="text-xs text-muted-foreground sm:col-span-2">
                {{
                    t(
                        'Every item gets this discount on its selling price. Type a rate below for any item that needs its own.',
                    )
                }}
            </p>
            <div class="flex flex-wrap items-center gap-3 sm:col-span-2">
                <label class="flex items-center gap-2 text-sm">
                    <Checkbox
                        :model-value="settings.is_active"
                        @update:model-value="
                            (v) => (settings.is_active = v === true)
                        "
                    />
                    {{ t('Active') }}
                </label>
                <Button
                    type="submit"
                    :disabled="settings.processing || !settings.isDirty"
                    data-test="save-price-list"
                    >{{ t('Save') }}</Button
                >
                <Button
                    type="button"
                    variant="ghost"
                    class="ml-auto text-destructive"
                    @click="remove"
                    ><Trash2 class="size-4" />{{ t('Delete') }}</Button
                >
            </div>
            <InputError :message="deleteError" class="sm:col-span-2" />
        </form>

        <section class="rounded-xl border bg-card p-4 text-sm shadow-xs">
            <h2 class="font-bold">
                {{
                    t('Customers on this list (:count)', {
                        count: list.customer_count,
                    })
                }}
            </h2>
            <p v-if="!list.customer_count" class="text-muted-foreground">
                {{
                    t(
                        'Nobody yet. Open a customer and choose this list under "Price list".',
                    )
                }}
            </p>
            <p v-else class="text-muted-foreground">
                {{ list.customers.map((c) => c.name).join(', ')
                }}<template v-if="list.customer_count > list.customers.length"
                    >…</template
                >
            </p>
            <Link
                :href="customersIndex('customers')"
                class="mt-1 inline-block text-primary underline-offset-2 hover:underline"
                >{{ t('Go to customers') }}</Link
            >
        </section>

        <section class="flex flex-col gap-3">
            <div class="flex flex-wrap items-center gap-3">
                <h2 class="mr-auto text-lg font-bold">{{ t('Rates') }}</h2>
                <label class="flex items-center gap-2 text-sm">
                    <Checkbox
                        :model-value="onlyFixed"
                        data-test="only-fixed"
                        @update:model-value="(v) => (onlyFixed = v === true)"
                    />
                    {{ t('Only items with their own rate') }}
                </label>
            </div>
            <div class="relative">
                <Search
                    class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                />
                <Input
                    v-model="search"
                    type="search"
                    class="pl-9"
                    :placeholder="t('Search items by name, code or barcode')"
                    data-test="rate-search"
                />
            </div>

            <ul class="divide-y rounded-xl border bg-card shadow-xs">
                <li
                    v-for="r in rows.data"
                    :key="r.id"
                    class="flex flex-wrap items-center gap-3 p-3"
                    :data-test="`rate-row-${r.code}`"
                >
                    <div class="min-w-0 flex-1">
                        <p class="truncate font-semibold">{{ label(r) }}</p>
                        <p class="text-xs text-muted-foreground tabular-nums">
                            {{ r.code }} · {{ t('Selling price') }}
                            {{ money(r.selling_price)
                            }}<template v-if="r.unit"> / {{ r.unit }}</template
                            ><template v-if="r.mrp">
                                · {{ t('MRP') }} {{ money(r.mrp) }}</template
                            >
                        </p>
                    </div>
                    <div class="grid w-40 gap-1">
                        <div class="relative">
                            <Input
                                :model-value="valueOf(r)"
                                type="number"
                                inputmode="decimal"
                                min="0"
                                step="0.01"
                                class="pr-8 text-right tabular-nums"
                                :placeholder="
                                    String(
                                        Number(
                                            listPrice(
                                                r.selling_price,
                                                settings.discount_pct || '0',
                                                null,
                                            ),
                                        ),
                                    )
                                "
                                :aria-label="
                                    t('Rate for :item', { item: label(r) })
                                "
                                :data-test="`rate-${r.code}`"
                                @update:model-value="
                                    (v) => (typed[r.id] = String(v ?? ''))
                                "
                            />
                            <button
                                v-if="valueOf(r) !== ''"
                                type="button"
                                class="absolute top-1/2 right-2 -translate-y-1/2 text-muted-foreground hover:text-foreground"
                                :aria-label="
                                    t('Use the list\'s rule for :item', {
                                        item: label(r),
                                    })
                                "
                                @click="typed[r.id] = ''"
                            >
                                <X class="size-4" />
                            </button>
                        </div>
                        <p class="text-right text-xs text-muted-foreground">
                            {{
                                valueOf(r).trim()
                                    ? t('Own rate')
                                    : t('By the rule')
                            }}
                            · {{ money(pays(r)) }}
                        </p>
                        <InputError :message="rowError(r)" />
                    </div>
                </li>
                <li
                    v-if="!rows.data.length"
                    class="p-6 text-center text-muted-foreground"
                >
                    {{ t('No items found.') }}
                </li>
            </ul>

            <nav
                v-if="rows.last_page > 1"
                class="flex items-center justify-between text-sm"
            >
                <Link
                    v-if="rows.prev_page_url"
                    :href="rows.prev_page_url"
                    preserve-scroll
                    class="text-primary"
                    >← {{ t('Previous') }}</Link
                ><span v-else />
                <span class="text-muted-foreground">{{
                    t('Page :page of :pages', {
                        page: rows.current_page,
                        pages: rows.last_page,
                    })
                }}</span>
                <Link
                    v-if="rows.next_page_url"
                    :href="rows.next_page_url"
                    preserve-scroll
                    class="text-primary"
                    >{{ t('Next') }} →</Link
                ><span v-else />
            </nav>
        </section>
        <div
            v-if="changed.length"
            class="sticky bottom-[calc(4.5rem+env(safe-area-inset-bottom))] z-20 rounded-xl border bg-card/95 p-3 shadow-lg backdrop-blur md:bottom-3"
        >
            <!-- Buttons on the left: pop-up messages appear bottom-right and would cover them. -->
            <div class="flex flex-wrap items-center gap-3">
                <Button
                    :disabled="rates.processing"
                    data-test="save-rates"
                    @click="saveRates"
                    >{{ t('Save rates') }}</Button
                >
                <Button
                    variant="ghost"
                    @click="
                        Object.keys(typed).forEach((id) => delete typed[id])
                    "
                    >{{ t('Undo') }}</Button
                >
                <span class="text-sm text-muted-foreground">{{
                    t(':count rates not saved', { count: changed.length })
                }}</span>
            </div>
        </div>
    </div>
</template>
