<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import {
    FileSpreadsheet,
    ImageOff,
    Layers,
    Plus,
    Search,
    Sparkles,
    TableProperties,
} from '@lucide/vue';
import { ref, watch } from 'vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useBusiness } from '@/composables/useBusiness';
import { useTrans } from '@/composables/useTrans';
import { formatMoney, formatPercent } from '@/lib/format';
import {
    bulkEdit,
    create,
    edit,
    importMethod as importPage,
    index,
} from '@/routes/products';
import {
    create as createGroup,
    edit as editGroup,
} from '@/routes/product-groups';

type ProductRow = {
    id: string;
    code: string;
    name: string;
    name_ta: string | null;
    image_url: string | null;
    category: string | null;
    brand: string | null;
    unit: string | null;
    /** Prices are per this pack ("strip"), decision #108. */
    price_unit?: string | null;
    purchase_price: string;
    selling_price: string;
    store_selling_price: string | null;
    mrp: string | null;
    gst_rate: string;
    barcode: string | null;
    track_stock: boolean;
    item_type: 'goods' | 'service';
    is_highlighted: boolean;
    is_active: boolean;
    /** One size of a product with sizes (Phase 12F). */
    group_id: string | null;
    size: string | null;
    /** Medicines (Phase 12G). */
    drug_schedule: string | null;
    is_narcotic: boolean;
    composition: string | null;
};

const props = defineProps<{
    products: {
        data: ProductRow[];
        total: number;
        last_page: number;
        links: { url: string | null; label: string; active: boolean }[];
    };
    filters: {
        search: string;
        category: string | null;
        brand: string | null;
        status: 'active' | 'inactive' | 'all';
        highlighted: boolean;
        type: 'goods' | 'service' | null;
        schedule: string | null;
    };
    categories: { id: string; name: string }[];
    brands: { id: string; name: string }[];
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Products', href: index() }] },
});

const { t, locale } = useTrans();

const search = ref(props.filters.search);
const category = ref(props.filters.category ?? '');
const brand = ref(props.filters.brand ?? '');
const status = ref(props.filters.status);
const highlighted = ref(props.filters.highlighted);
const type = ref(props.filters.type ?? '');
const schedule = ref(props.filters.schedule ?? '');
const { has } = useBusiness();

let timer: ReturnType<typeof setTimeout> | undefined;
watch(search, () => {
    clearTimeout(timer);
    timer = setTimeout(reload, 300);
});
watch([category, brand, status, highlighted, type, schedule], reload);

function reload(): void {
    router.get(
        index(),
        {
            search: search.value || undefined,
            category: category.value || undefined,
            brand: brand.value || undefined,
            status: status.value,
            highlighted: highlighted.value ? 1 : undefined,
            type: type.value || undefined,
            schedule: schedule.value || undefined,
        },
        { preserveState: true, preserveScroll: true, replace: true },
    );
}

function displayName(p: ProductRow): string {
    return locale.value === 'ta' && p.name_ta ? p.name_ta : p.name;
}
</script>

<template>
    <Head :title="t('Products')" />

    <div class="mx-auto flex w-full max-w-7xl flex-col gap-5 p-4 md:p-6">
        <header class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="text-2xl font-extrabold tracking-tight">
                    {{ t('Products') }}
                </h1>
                <p class="text-sm text-muted-foreground">
                    {{
                        t(
                            ':count products in your catalogue. Prices shown are for this store.',
                            { count: products.total },
                        )
                    }}
                </p>
            </div>
            <div class="flex flex-wrap gap-2">
                <Button variant="outline" as-child
                    ><Link :href="importPage()"
                        ><FileSpreadsheet class="size-4" />{{
                            t('Upload Excel')
                        }}</Link
                    ></Button
                >
                <Button variant="outline" as-child
                    ><Link :href="bulkEdit()"
                        ><TableProperties class="size-4" />{{
                            t('Bulk edit prices')
                        }}</Link
                    ></Button
                >
                <Button variant="outline" as-child
                    ><Link :href="createGroup()" data-test="new-group"
                        ><Layers class="size-4" />{{
                            t('New product with sizes')
                        }}</Link
                    ></Button
                >
                <Button as-child
                    ><Link :href="create()" data-test="new-product"
                        ><Plus class="size-4" />{{ t('New product') }}</Link
                    ></Button
                >
            </div>
        </header>

        <div class="flex flex-wrap items-center gap-3">
            <div class="relative min-w-60 flex-1">
                <Search
                    class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                />
                <Input
                    id="product-search"
                    v-model="search"
                    type="search"
                    class="pl-9"
                    :placeholder="t('Name, Tamil name, code or barcode')"
                />
            </div>
            <select
                id="filter-category"
                v-model="category"
                class="h-9 rounded-md border border-input bg-card px-3 text-sm"
                :aria-label="t('Category')"
            >
                <option value="">{{ t('All categories') }}</option>
                <option v-for="c in categories" :key="c.id" :value="c.id">
                    {{ c.name }}
                </option>
            </select>
            <select
                id="filter-brand"
                v-model="brand"
                class="h-9 rounded-md border border-input bg-card px-3 text-sm"
                :aria-label="t('Brand')"
            >
                <option value="">{{ t('All brands') }}</option>
                <option v-for="b in brands" :key="b.id" :value="b.id">
                    {{ b.name }}
                </option>
            </select>
            <select
                id="filter-status"
                v-model="status"
                class="h-9 rounded-md border border-input bg-card px-3 text-sm"
                :aria-label="t('Status')"
            >
                <option value="active">{{ t('Active') }}</option>
                <option value="inactive">{{ t('Switched off') }}</option>
                <option value="all">{{ t('All') }}</option>
            </select>
            <select
                id="filter-type"
                v-model="type"
                class="h-9 rounded-md border border-input bg-card px-3 text-sm"
                :aria-label="t('Goods or services')"
            >
                <option value="">{{ t('Goods and services') }}</option>
                <option value="goods">{{ t('Goods only') }}</option>
                <option value="service">{{ t('Services only') }}</option>
            </select>
            <select
                v-if="has('drugs') || schedule"
                id="filter-schedule"
                v-model="schedule"
                class="h-9 rounded-md border border-input bg-card px-3 text-sm"
                :aria-label="t('Schedule')"
            >
                <option value="">{{ t('Any schedule') }}</option>
                <option v-for="s in ['H', 'H1', 'X', 'C']" :key="s" :value="s">
                    {{ t('Schedule :s', { s }) }}
                </option>
                <option value="narcotic">{{ t('Narcotic') }}</option>
            </select>
            <label class="flex items-center gap-2 text-sm"
                ><input
                    v-model="highlighted"
                    type="checkbox"
                    class="accent-primary"
                />{{ t('Quick-bill tiles only') }}</label
            >
        </div>

        <div class="overflow-x-auto rounded-xl border bg-card shadow-xs">
            <table class="w-full min-w-[860px] text-sm">
                <thead
                    class="bg-muted/60 text-left text-xs tracking-wide text-muted-foreground uppercase"
                >
                    <tr>
                        <th class="px-4 py-3 font-semibold">
                            {{ t('Product') }}
                        </th>
                        <th class="px-4 py-3 font-semibold">
                            {{ t('Category') }}
                        </th>
                        <th class="px-4 py-3 font-semibold">{{ t('Unit') }}</th>
                        <th class="px-4 py-3 text-right font-semibold">
                            {{ t('Buy') }}
                        </th>
                        <th class="px-4 py-3 text-right font-semibold">
                            {{ t('Sell') }}
                        </th>
                        <th class="px-4 py-3 text-right font-semibold">MRP</th>
                        <th class="px-4 py-3 text-right font-semibold">GST</th>
                        <th class="px-4 py-3 font-semibold">
                            {{ t('Barcode') }}
                        </th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <tr
                        v-for="p in products.data"
                        :key="p.id"
                        class="cursor-pointer hover:bg-muted/30"
                        :class="!p.is_active ? 'opacity-60' : ''"
                        @click="router.visit(edit(p.id))"
                    >
                        <td class="px-4 py-2.5">
                            <div class="flex items-center gap-3">
                                <img
                                    v-if="p.image_url"
                                    :src="p.image_url"
                                    alt=""
                                    class="size-10 shrink-0 rounded-md border object-cover"
                                    loading="lazy"
                                />
                                <span
                                    v-else
                                    class="flex size-10 shrink-0 items-center justify-center rounded-md border bg-muted text-muted-foreground"
                                    ><ImageOff class="size-4"
                                /></span>
                                <div class="min-w-0">
                                    <Link
                                        :href="edit(p.id)"
                                        class="font-semibold hover:underline"
                                        @click.stop
                                        >{{ displayName(p) }}</Link
                                    >
                                    <p
                                        class="flex items-center gap-1.5 text-xs text-muted-foreground"
                                    >
                                        {{ p.code
                                        }}<template v-if="p.brand">
                                            · {{ p.brand }}</template
                                        >
                                        <Link
                                            v-if="p.group_id"
                                            :href="editGroup(p.group_id)"
                                            class="flex items-center gap-1 rounded bg-primary/10 px-1.5 py-px font-semibold text-primary hover:underline"
                                            data-test="size-badge"
                                            @click.stop
                                            ><Layers class="size-3" />{{
                                                t('All sizes')
                                            }}</Link
                                        >
                                        <span
                                            v-if="p.item_type === 'service'"
                                            class="rounded bg-primary/10 px-1.5 py-px font-semibold text-primary"
                                            >{{ t('Service') }}</span
                                        >
                                        <span
                                            v-if="p.drug_schedule"
                                            class="rounded bg-saffron/15 px-1.5 py-px font-semibold text-saffron"
                                            data-test="schedule-badge"
                                            >{{
                                                t('Schedule :s', {
                                                    s: p.drug_schedule,
                                                })
                                            }}</span
                                        >
                                        <span
                                            v-if="p.is_narcotic"
                                            class="rounded bg-destructive/10 px-1.5 py-px font-semibold text-destructive"
                                            >{{ t('Narcotic') }}</span
                                        >
                                        <Sparkles
                                            v-if="p.is_highlighted"
                                            class="size-3 text-saffron"
                                            :aria-label="t('Quick-bill tile')"
                                        />
                                    </p>
                                </div>
                            </div>
                        </td>
                        <td class="px-4 py-2.5 text-muted-foreground">
                            {{ p.category ?? '—' }}
                        </td>
                        <td class="px-4 py-2.5">{{ p.unit }}</td>
                        <td
                            class="px-4 py-2.5 text-right text-muted-foreground tabular-nums"
                        >
                            {{ formatMoney(p.purchase_price, locale) }}
                        </td>
                        <td
                            class="px-4 py-2.5 text-right font-semibold tabular-nums"
                        >
                            {{
                                formatMoney(
                                    p.store_selling_price ?? p.selling_price,
                                    locale,
                                )
                            }}
                            <span
                                v-if="p.price_unit"
                                class="block text-[11px] font-normal text-muted-foreground"
                                >{{
                                    t('per :unit', { unit: p.price_unit })
                                }}</span
                            >
                            <span
                                v-if="p.store_selling_price"
                                class="block text-[11px] font-normal text-saffron"
                                >{{ t('Store price') }}</span
                            >
                        </td>
                        <td class="px-4 py-2.5 text-right tabular-nums">
                            {{ formatMoney(p.mrp, locale) }}
                        </td>
                        <td class="px-4 py-2.5 text-right tabular-nums">
                            {{ formatPercent(p.gst_rate) }}
                        </td>
                        <td
                            class="px-4 py-2.5 font-mono text-xs text-muted-foreground"
                        >
                            {{ p.barcode ?? '—' }}
                        </td>
                    </tr>
                    <tr v-if="products.data.length === 0">
                        <td
                            colspan="8"
                            class="px-4 py-12 text-center text-muted-foreground"
                        >
                            <template v-if="search || category || brand">{{
                                t('No matches. Try another word.')
                            }}</template>
                            <template v-else>
                                {{ t('No products yet.') }}
                                <Link
                                    :href="create()"
                                    class="font-semibold text-primary underline"
                                    >{{ t('Add one') }}</Link
                                >
                                {{ t('or') }}
                                <Link
                                    :href="importPage()"
                                    class="font-semibold text-primary underline"
                                    >{{ t('upload your Excel list') }}</Link
                                >.
                            </template>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <nav
            v-if="products.last_page > 1"
            class="flex flex-wrap justify-center gap-1"
            :aria-label="t('Pages')"
        >
            <Button
                v-for="link in products.links"
                :key="link.label"
                size="sm"
                :variant="link.active ? 'default' : 'outline'"
                :disabled="!link.url"
                @click="
                    link.url &&
                    router.get(
                        link.url,
                        {},
                        { preserveScroll: true, preserveState: true },
                    )
                "
                ><span v-html="link.label"
            /></Button>
        </nav>
    </div>
</template>
