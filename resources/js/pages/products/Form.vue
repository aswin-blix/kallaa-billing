<script setup lang="ts">
import { Head, Link, router, setLayoutProps, useForm } from '@inertiajs/vue3';
import {
    Camera,
    History,
    ImageOff,
    ImagePlus,
    Package,
    Plus,
    Store,
    Wrench,
    X,
} from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import MedicineFields from '@/components/MedicineFields.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useBusiness } from '@/composables/useBusiness';
import { useTrans } from '@/composables/useTrans';
import { formatMoney } from '@/lib/format';
import { resizeImage } from '@/lib/image';
import { store as createMaster } from '@/routes/masters';
import {
    create as createGroup,
    edit as editGroup,
} from '@/routes/product-groups';
import {
    index,
    leaveGroup,
    store as createProduct,
    storeSettings,
    update as updateProduct,
} from '@/routes/products';

type Option = { id: string; name: string };
type UnitOption = {
    id: string;
    name: string;
    short_name: string;
    decimals: number;
};
type Product = Record<string, unknown> & {
    id: string;
    code: string;
    name: string;
    image_url: string | null;
    store_price: string | null;
    store_min_stock: string | null;
    mrp: string | null;
    /** Unit, pack size and price basis are fixed once it has stock. */
    has_stock?: boolean;
    /** A size of a product with sizes (Phase 12F). */
    group: {
        id: string;
        name: string;
        option1_name: string;
        option2_name: string | null;
        size: string | null;
    } | null;
};
type HistoryEntry = {
    id: string;
    field: string;
    old: string | null;
    new: string | null;
    source: string;
    storeId: string | null;
    by: string | null;
    at: string;
};

const props = defineProps<{
    product: Product | null;
    nextCode: string | null;
    categories: (Option & { parent_id: string | null })[];
    brands: Option[];
    units: UnitOption[];
    gstRates: string[];
    drugSchedules: string[];
    history?: HistoryEntry[];
}>();

const { t, locale } = useTrans();
const { has, itemType } = useBusiness();
const isEdit = computed(() => props.product !== null);
/** A size: name, category, brand and photo are set once on its group. */
const inGroup = computed(() => props.product?.group ?? null);
function leave(): void {
    if (!props.product) return;
    if (
        !window.confirm(
            t(
                'Take this size out of its group? It carries on as a product of its own with its full name.',
            ),
        )
    ) {
        return;
    }
    router.post(leaveGroup(props.product.id).url);
}

watch(
    () => props.product?.id,
    () =>
        setLayoutProps({
            breadcrumbs: [
                { title: 'Products', href: index() },
                {
                    title: props.product ? props.product.name : 'New product',
                    href: index(),
                },
            ],
        }),
    { immediate: true },
);

const value = (key: string, fallback: unknown = '') => {
    const v = props.product?.[key];
    return v === null || v === undefined ? fallback : v;
};
const startType = String(value('item_type', itemType.value)) as
    | 'goods'
    | 'service';
/** First unit that fits: pieces for goods, a job / visit / hour for a service. */
function defaultUnit(type: 'goods' | 'service'): string {
    const wanted =
        type === 'service' ? ['job', 'visit', 'hr', 'session', 'nos'] : ['pcs'];
    for (const short of wanted) {
        const unit = props.units.find((u) => u.short_name === short);
        if (unit) return unit.id;
    }
    return props.units[0]?.id ?? '';
}
const pcsUnit = defaultUnit(startType);

const form = useForm({
    name: String(value('name')),
    name_ta: String(value('name_ta')),
    item_type: startType,
    code: isEdit.value ? String(value('code')) : '',
    category_id: String(value('category_id')),
    brand_id: String(value('brand_id')),
    unit_id: String(value('unit_id', pcsUnit)),
    secondary_unit_id: String(value('secondary_unit_id')),
    secondary_unit_factor: String(value('secondary_unit_factor')),
    // Prices per pack (decision #108): selling price, MRP and purchase price are for one pack.
    prices_per_pack: Boolean(value('prices_per_pack', false)),
    purchase_price: String(value('purchase_price', '')),
    selling_price: String(value('selling_price', '')),
    mrp: String(value('mrp')),
    gst_rate: String(Number(value('gst_rate', 0))),
    price_includes_tax: Boolean(value('price_includes_tax', true)),
    hsn: String(value('hsn')),
    barcode: String(value('barcode')),
    scale_code: String(value('scale_code')),
    track_stock: Boolean(value('track_stock', true)),
    allow_negative_stock: Boolean(value('allow_negative_stock', false)),
    // Batch and expiry (Phase 12E): on by default for a new product of a medical store.
    track_batches: Boolean(
        value('track_batches', !props.product && has('batches')),
    ),
    min_stock: String(value('min_stock', '0')),
    is_highlighted: Boolean(value('is_highlighted', false)),
    description: String(value('description')),
    is_active: Boolean(value('is_active', true)),
    drug_schedule: String(value('drug_schedule')),
    manufacturer: String(value('manufacturer')),
    composition: String(value('composition')),
    is_narcotic: Boolean(value('is_narcotic', false)),
    image: null as File | null,
    remove_image: false,
    add_another: false,
});

const isService = computed(() => form.item_type === 'service');
/** Medicine details: for medicine businesses, and for any product that already has some. */
const showMedicine = computed(
    () =>
        !isService.value &&
        (has('drugs') ||
            !!props.product?.drug_schedule ||
            !!props.product?.manufacturer ||
            !!props.product?.composition ||
            !!props.product?.is_narcotic),
);
watch(
    () => form.item_type,
    (type) => {
        if (type === 'service') {
            // Work, not goods: nothing to count, weigh or scan.
            form.track_stock = false;
            form.mrp = '';
            form.barcode = '';
            form.scale_code = '';
            form.secondary_unit_id = '';
        } else if (!isEdit.value) {
            form.track_stock = true;
        }
        if (!isEdit.value) form.unit_id = defaultUnit(type);
    },
);

// ---- image ----
const preview = ref<string | null>(props.product?.image_url ?? null);
const imageError = ref<string | null>(null);

async function onImage(event: Event): Promise<void> {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0];
    input.value = '';
    if (!file) return;

    try {
        imageError.value = null;
        const resized = await resizeImage(file, 1000, 500 * 1024);
        form.image = resized;
        form.remove_image = false;
        preview.value = URL.createObjectURL(resized);
    } catch {
        imageError.value = t(
            'That file could not be read as a photo. Try a JPG or PNG.',
        );
    }
}

function removeImage(): void {
    form.image = null;
    form.remove_image = true;
    preview.value = null;
}

// ---- money helpers ----
const unitLabel = computed(
    () => props.units.find((u) => u.id === form.unit_id)?.short_name ?? '',
);
const packLabel = computed(
    () =>
        props.units.find((u) => u.id === form.secondary_unit_id)?.short_name ??
        '',
);
const hasPack = computed(
    () => !!form.secondary_unit_id && Number(form.secondary_unit_factor) > 0,
);
const pricesPerPack = computed(() => hasPack.value && form.prices_per_pack);
/** What the prices are for, shown beside each price ("per strip"). */
const priceFor = computed(() =>
    pricesPerPack.value ? packLabel.value : unitLabel.value,
);
const stocked = computed(() => !!props.product?.has_stock);
// A medicine is priced as printed: per strip. Picking a pack on a new item of a medicine business
// suggests that; the owner can switch back.
watch(
    () => form.secondary_unit_id,
    (id) => {
        if (!id) form.prices_per_pack = false;
        else if (!isEdit.value && has('drugs')) form.prices_per_pack = true;
    },
);
const margin = computed(() => {
    const buy = Number(form.purchase_price);
    const sell = Number(form.selling_price);
    if (!sell || Number.isNaN(buy) || Number.isNaN(sell)) return null;
    const gst = Number(form.gst_rate) || 0;
    const netSell = form.price_includes_tax ? sell / (1 + gst / 100) : sell;
    const profit = netSell - buy;
    return {
        profit,
        percent: buy > 0 ? (profit / buy) * 100 : null,
        tax: form.price_includes_tax ? sell - netSell : (sell * gst) / 100,
    };
});

function submit(addAnother = false): void {
    form.add_another = addAnother;
    form.transform((data) => ({
        ...Object.fromEntries(
            Object.entries(data).map(([k, v]) => [k, v === '' ? null : v]),
        ),
        price_includes_tax: data.price_includes_tax ? 1 : 0,
        track_stock: data.track_stock ? 1 : 0,
        allow_negative_stock: data.allow_negative_stock ? 1 : 0,
        track_batches: data.track_batches && data.track_stock ? 1 : 0,
        is_highlighted: data.is_highlighted ? 1 : 0,
        is_active: data.is_active ? 1 : 0,
        is_narcotic: data.is_narcotic ? 1 : 0,
        remove_image: data.remove_image ? 1 : 0,
        add_another: data.add_another ? 1 : 0,
    }));

    const url = isEdit.value
        ? updateProduct(props.product!.id).url
        : createProduct().url;
    form.post(url, {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            if (addAnother) {
                form.reset();
                preview.value = null;
            }
        },
    });
}

// ---- quick add category / brand without leaving the form ----
const quickAdd = ref<'categories' | 'brands' | null>(null);
const quickForm = useForm({ name: '', is_active: true });

function saveQuick(): void {
    const kind = quickAdd.value!;
    const name = quickForm.name.trim();
    quickForm.post(createMaster(kind).url, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            router.reload({
                only: ['categories', 'brands'],
                onSuccess: () => {
                    const list =
                        kind === 'categories' ? props.categories : props.brands;
                    const added = list.find(
                        (x) => x.name.toLowerCase() === name.toLowerCase(),
                    );
                    if (added) {
                        if (kind === 'categories') form.category_id = added.id;
                        else form.brand_id = added.id;
                    }
                },
            });
            quickForm.reset();
            quickAdd.value = null;
        },
    });
}

// ---- this store's price ----
const storeForm = useForm({
    selling_price: props.product?.store_price ?? '',
    min_stock: props.product?.store_min_stock ?? '',
});

function saveStore(): void {
    storeForm
        .transform((d) => ({
            selling_price: d.selling_price === '' ? null : d.selling_price,
            min_stock: d.min_stock === '' ? null : d.min_stock,
        }))
        .put(storeSettings(props.product!.id).url, { preserveScroll: true });
}

const fieldLabel: Record<string, string> = {
    selling_price: 'Selling price',
    purchase_price: 'Purchase price',
    mrp: 'MRP',
};
const sourceLabel: Record<string, string> = {
    form: 'Edited',
    bulk_edit: 'Bulk edit',
    import: 'Excel upload',
};

function when(iso: string): string {
    return new Intl.DateTimeFormat(locale.value === 'ta' ? 'ta-IN' : 'en-IN', {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        hour: 'numeric',
        minute: '2-digit',
    }).format(new Date(iso));
}

const selectClass =
    'h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none';
</script>

<template>
    <Head :title="isEdit ? product!.name : t('New product')" />

    <form
        class="mx-auto flex w-full max-w-5xl flex-col gap-6 p-4 md:p-6"
        @submit.prevent="submit(false)"
    >
        <header class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="text-2xl font-extrabold tracking-tight">
                    {{ isEdit ? product!.name : t('New product') }}
                </h1>
                <p class="text-sm text-muted-foreground">
                    {{
                        isEdit
                            ? t('Code :code · shared by all your stores', {
                                  code: product!.code,
                              })
                            : t(
                                  'Shared by all your stores. Each store can set its own price later.',
                              )
                    }}
                </p>
            </div>
            <div class="flex gap-2">
                <Button type="button" variant="outline" as-child
                    ><Link :href="index()">{{ t('Cancel') }}</Link></Button
                >
                <Button
                    v-if="!isEdit"
                    type="button"
                    variant="outline"
                    :disabled="form.processing"
                    @click="submit(true)"
                    >{{ t('Save and add another') }}</Button
                >
                <Button
                    type="submit"
                    :disabled="form.processing"
                    data-test="save-product"
                    >{{ t('Save') }}</Button
                >
            </div>
        </header>

        <div
            v-if="inGroup"
            class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-primary/30 bg-primary/5 p-4 text-sm"
            data-test="size-banner"
        >
            <p>
                {{
                    t(
                        'This is the :size size of :name. Name, category, brand and photo are set on the product with sizes.',
                        { size: inGroup.size ?? '', name: inGroup.name },
                    )
                }}
            </p>
            <div class="flex gap-2">
                <Button size="sm" as-child
                    ><Link :href="editGroup(inGroup.id)">{{
                        t('All sizes')
                    }}</Link></Button
                >
                <Button
                    size="sm"
                    variant="outline"
                    type="button"
                    data-test="leave-group"
                    @click="leave"
                    >{{ t('Take out of group') }}</Button
                >
            </div>
        </div>
        <div
            v-else-if="isEdit && form.item_type === 'goods'"
            class="flex flex-wrap items-center justify-between gap-3 rounded-xl border bg-card p-3 text-sm"
        >
            <p class="text-muted-foreground">
                {{
                    t(
                        'Sold in more than one size, like 100 g and 1 kg? Keep them together as one product with sizes.',
                    )
                }}
            </p>
            <Button size="sm" variant="outline" as-child
                ><Link
                    :href="createGroup({ query: { from: product!.id } })"
                    data-test="make-sizes"
                    >{{ t('Add sizes') }}</Link
                ></Button
            >
        </div>

        <div class="grid gap-6 lg:grid-cols-[1fr_300px]">
            <div class="flex flex-col gap-6">
                <!-- Basic -->
                <section
                    class="grid gap-4 rounded-xl border bg-card p-5 shadow-xs sm:grid-cols-2"
                >
                    <h2 class="font-bold sm:col-span-2">
                        {{ t('Basic details') }}
                    </h2>
                    <fieldset
                        v-if="!inGroup"
                        class="grid grid-cols-2 gap-2 sm:col-span-2"
                    >
                        <legend class="sr-only">{{ t('What is it?') }}</legend>
                        <label
                            class="flex cursor-pointer items-start gap-3 rounded-lg border p-3 has-checked:border-primary has-checked:bg-primary/5 has-focus-visible:ring-2 has-focus-visible:ring-ring"
                            data-test="item-type-goods"
                        >
                            <input
                                v-model="form.item_type"
                                type="radio"
                                name="item_type"
                                value="goods"
                                class="sr-only"
                            />
                            <Package
                                class="mt-0.5 size-5 shrink-0 text-primary"
                                aria-hidden="true"
                            />
                            <span class="grid gap-0.5 text-sm"
                                ><span class="font-semibold">{{
                                    t('Goods')
                                }}</span
                                ><span class="text-xs text-muted-foreground">{{
                                    t('Things you sell, like rice or a phone.')
                                }}</span></span
                            >
                        </label>
                        <label
                            class="flex cursor-pointer items-start gap-3 rounded-lg border p-3 has-checked:border-primary has-checked:bg-primary/5 has-focus-visible:ring-2 has-focus-visible:ring-ring"
                            data-test="item-type-service"
                        >
                            <input
                                v-model="form.item_type"
                                type="radio"
                                name="item_type"
                                value="service"
                                class="sr-only"
                            />
                            <Wrench
                                class="mt-0.5 size-5 shrink-0 text-primary"
                                aria-hidden="true"
                            />
                            <span class="grid gap-0.5 text-sm"
                                ><span class="font-semibold">{{
                                    t('Service')
                                }}</span
                                ><span class="text-xs text-muted-foreground">{{
                                    t(
                                        'Work you do, like a haircut, a repair or a visit. No stock.',
                                    )
                                }}</span></span
                            >
                        </label>
                        <InputError
                            class="col-span-2"
                            :message="form.errors.item_type"
                        />
                    </fieldset>
                    <div class="grid gap-1.5 sm:col-span-2">
                        <Label for="name"
                            >{{ t('Name') }}
                            <span class="text-destructive">*</span></Label
                        >
                        <Input
                            id="name"
                            v-model="form.name"
                            required
                            autofocus
                            :disabled="!!inGroup"
                            :placeholder="
                                isService
                                    ? t('e.g. HAIRCUT')
                                    : t('e.g. PONNI RICE')
                            "
                        />
                        <InputError :message="form.errors.name" />
                    </div>
                    <div class="grid gap-1.5 sm:col-span-2">
                        <Label for="name_ta"
                            >{{ t('Name in Tamil') }}
                            <span class="text-muted-foreground"
                                >({{
                                    t(
                                        'printed on bills when the bill language is Tamil',
                                    )
                                }})</span
                            ></Label
                        >
                        <Input
                            id="name_ta"
                            v-model="form.name_ta"
                            :disabled="!!inGroup"
                            lang="ta"
                            :placeholder="
                                isService ? 'முடி வெட்டுதல்' : 'பொன்னி அரிசி'
                            "
                        />
                        <InputError :message="form.errors.name_ta" />
                    </div>
                    <div class="grid gap-1.5">
                        <div class="flex items-center justify-between">
                            <Label for="category_id">{{ t('Category') }}</Label>
                            <button
                                v-if="!inGroup"
                                type="button"
                                class="flex items-center gap-1 text-xs font-semibold text-primary"
                                @click="quickAdd = 'categories'"
                            >
                                <Plus class="size-3" />{{ t('New') }}
                            </button>
                        </div>
                        <select
                            id="category_id"
                            v-model="form.category_id"
                            :class="selectClass"
                            :disabled="!!inGroup"
                        >
                            <option value="">{{ t('None') }}</option>
                            <option
                                v-for="c in categories"
                                :key="c.id"
                                :value="c.id"
                            >
                                {{ c.parent_id ? '— ' : '' }}{{ c.name }}
                            </option>
                        </select>
                        <InputError :message="form.errors.category_id" />
                    </div>
                    <div class="grid gap-1.5">
                        <div class="flex items-center justify-between">
                            <Label for="brand_id">{{ t('Brand') }}</Label>
                            <button
                                v-if="!inGroup"
                                type="button"
                                class="flex items-center gap-1 text-xs font-semibold text-primary"
                                @click="quickAdd = 'brands'"
                            >
                                <Plus class="size-3" />{{ t('New') }}
                            </button>
                        </div>
                        <select
                            id="brand_id"
                            v-model="form.brand_id"
                            :class="selectClass"
                            :disabled="!!inGroup"
                        >
                            <option value="">{{ t('None') }}</option>
                            <option
                                v-for="b in brands"
                                :key="b.id"
                                :value="b.id"
                            >
                                {{ b.name }}
                            </option>
                        </select>
                        <InputError :message="form.errors.brand_id" />
                    </div>
                    <div class="grid gap-1.5">
                        <Label for="unit_id"
                            >{{ t('Sold in') }}
                            <span class="text-destructive">*</span></Label
                        >
                        <select
                            id="unit_id"
                            v-model="form.unit_id"
                            :class="selectClass"
                            :disabled="stocked"
                            required
                        >
                            <option
                                v-for="u in units"
                                :key="u.id"
                                :value="u.id"
                            >
                                {{ u.name }} ({{ u.short_name }})
                            </option>
                        </select>
                        <p v-if="stocked" class="text-xs text-muted-foreground">
                            {{ t('Fixed: this item already has stock.') }}
                        </p>
                        <InputError :message="form.errors.unit_id" />
                    </div>
                    <div class="grid gap-1.5">
                        <Label for="code">{{ t('Code') }}</Label>
                        <Input
                            id="code"
                            v-model="form.code"
                            class="uppercase"
                            :placeholder="nextCode ?? ''"
                        />
                        <p v-if="!isEdit" class="text-xs text-muted-foreground">
                            {{
                                t('Leave empty to use :code.', {
                                    code: nextCode ?? '',
                                })
                            }}
                        </p>
                        <InputError :message="form.errors.code" />
                    </div>
                    <label
                        class="flex items-start gap-3 rounded-lg border p-3 sm:col-span-2"
                    >
                        <Checkbox
                            id="is_highlighted"
                            v-model="form.is_highlighted"
                        />
                        <span class="grid gap-0.5 text-sm">
                            <span class="font-semibold">{{
                                t('Show as a quick-bill tile')
                            }}</span>
                            <span class="text-xs text-muted-foreground">{{
                                t(
                                    'Fast sellers appear as big buttons on the Simple billing screen.',
                                )
                            }}</span>
                        </span>
                    </label>
                </section>

                <!-- Price & tax -->

                <section
                    v-if="showMedicine"
                    class="grid gap-4 rounded-xl border bg-card p-5 shadow-xs sm:grid-cols-2"
                    data-test="medicine-details"
                >
                    <div class="sm:col-span-2">
                        <h2 class="font-bold">{{ t('Medicine details') }}</h2>
                        <p v-if="inGroup" class="text-sm text-muted-foreground">
                            {{
                                t(
                                    'The same for every size. Change them on the page of :name.',
                                    { name: inGroup.name },
                                )
                            }}
                        </p>
                    </div>
                    <MedicineFields
                        v-model:schedule="form.drug_schedule"
                        v-model:manufacturer="form.manufacturer"
                        v-model:composition="form.composition"
                        v-model:narcotic="form.is_narcotic"
                        :schedules="drugSchedules"
                        :errors="form.errors"
                        :disabled="!!inGroup"
                    />
                </section>
                <section
                    class="grid gap-4 rounded-xl border bg-card p-5 shadow-xs sm:grid-cols-3"
                >
                    <h2 class="font-bold sm:col-span-3">
                        {{ t('Price and tax') }}
                    </h2>
                    <div class="grid gap-1.5">
                        <Label for="purchase_price"
                            ><template v-if="isService"
                                >{{ t('Cost to you') }}
                                <span class="text-muted-foreground"
                                    >({{ t('optional') }})</span
                                ></template
                            ><template v-else
                                >{{ t('Purchase price') }}
                                <span class="text-destructive"
                                    >*</span
                                ></template
                            >
                            <span
                                v-if="hasPack && !isService"
                                class="font-normal text-muted-foreground"
                                >{{ t('per :unit', { unit: priceFor }) }}</span
                            ></Label
                        >
                        <Input
                            id="purchase_price"
                            v-model="form.purchase_price"
                            type="number"
                            step="0.01"
                            min="0"
                            inputmode="decimal"
                            :required="!isService"
                        />
                        <InputError :message="form.errors.purchase_price" />
                    </div>
                    <div class="grid gap-1.5">
                        <Label for="selling_price"
                            >{{ t('Selling price') }}
                            <span class="text-destructive">*</span>
                            <span
                                v-if="hasPack && !isService"
                                class="font-normal text-muted-foreground"
                                >{{ t('per :unit', { unit: priceFor }) }}</span
                            ></Label
                        >
                        <Input
                            id="selling_price"
                            v-model="form.selling_price"
                            type="number"
                            step="0.01"
                            min="0"
                            inputmode="decimal"
                            required
                        />
                        <InputError :message="form.errors.selling_price" />
                    </div>
                    <div v-if="!isService" class="grid gap-1.5">
                        <Label for="mrp"
                            >MRP
                            <span
                                v-if="hasPack"
                                class="font-normal text-muted-foreground"
                                >{{ t('per :unit', { unit: priceFor }) }}</span
                            ></Label
                        >
                        <Input
                            id="mrp"
                            v-model="form.mrp"
                            type="number"
                            step="0.01"
                            min="0"
                            inputmode="decimal"
                        />
                        <InputError :message="form.errors.mrp" />
                    </div>
                    <div class="grid gap-1.5">
                        <Label for="gst_rate">{{ t('GST rate') }}</Label>
                        <select
                            id="gst_rate"
                            v-model="form.gst_rate"
                            :class="selectClass"
                        >
                            <option
                                v-for="rate in gstRates"
                                :key="rate"
                                :value="rate"
                            >
                                {{ rate }}%
                            </option>
                        </select>
                        <InputError :message="form.errors.gst_rate" />
                    </div>
                    <div class="grid gap-1.5">
                        <Label for="hsn">{{
                            isService ? t('SAC code') : t('HSN code')
                        }}</Label>
                        <Input
                            id="hsn"
                            v-model="form.hsn"
                            inputmode="numeric"
                            maxlength="8"
                            :placeholder="isService ? '998729' : '10063020'"
                        />
                        <p
                            v-if="isService"
                            class="text-xs text-muted-foreground"
                        >
                            {{ t('Service codes start with 99.') }}
                        </p>
                        <InputError :message="form.errors.hsn" />
                    </div>
                    <label
                        class="flex items-center gap-2 self-end pb-2 text-sm"
                    >
                        <Checkbox
                            id="price_includes_tax"
                            v-model="form.price_includes_tax"
                        />
                        {{ t('Price includes GST') }}
                    </label>
                    <p
                        v-if="margin"
                        class="rounded-lg bg-muted px-3 py-2 text-sm sm:col-span-3"
                        aria-live="polite"
                    >
                        {{
                            t('Profit per :unit: :profit', {
                                unit: priceFor,
                                profit: formatMoney(margin.profit, locale),
                            })
                        }}
                        <template v-if="margin.percent !== null">
                            ({{ margin.percent.toFixed(1) }}%)</template
                        >
                        ·
                        {{
                            t('GST in price: :tax', {
                                tax: formatMoney(margin.tax, locale),
                            })
                        }}
                        <span
                            v-if="margin.profit < 0"
                            class="font-semibold text-destructive"
                        >
                            · {{ t('Selling below cost') }}</span
                        >
                    </p>
                </section>

                <!-- Stock -->
                <section
                    v-if="!isService"
                    class="grid gap-4 rounded-xl border bg-card p-5 shadow-xs sm:grid-cols-2"
                >
                    <h2 class="font-bold sm:col-span-2">{{ t('Stock') }}</h2>
                    <fieldset class="grid gap-2 sm:col-span-2 sm:grid-cols-2">
                        <legend class="sr-only">
                            {{ t('Stock tracking') }}
                        </legend>
                        <label
                            class="flex cursor-pointer gap-3 rounded-lg border p-3 has-checked:border-primary has-checked:bg-primary/5"
                        >
                            <input
                                v-model="form.track_stock"
                                type="radio"
                                name="track_stock"
                                :value="true"
                                class="mt-1 accent-primary"
                            />
                            <span class="grid gap-0.5 text-sm"
                                ><span class="font-semibold">{{
                                    t('Keep stock')
                                }}</span
                                ><span class="text-xs text-muted-foreground">{{
                                    t('Purchases add stock, bills reduce it.')
                                }}</span></span
                            >
                        </label>
                        <label
                            class="flex cursor-pointer gap-3 rounded-lg border p-3 has-checked:border-primary has-checked:bg-primary/5"
                        >
                            <input
                                v-model="form.track_stock"
                                type="radio"
                                name="track_stock"
                                :value="false"
                                class="mt-1 accent-primary"
                            />
                            <span class="grid gap-0.5 text-sm"
                                ><span class="font-semibold">{{
                                    t("Don't keep stock")
                                }}</span
                                ><span class="text-xs text-muted-foreground">{{
                                    t(
                                        'For items you never count, like carry bags.',
                                    )
                                }}</span></span
                            >
                        </label>
                    </fieldset>
                    <template v-if="form.track_stock">
                        <div class="grid gap-1.5">
                            <Label for="min_stock"
                                >{{ t('Warn me below') }} ({{
                                    unitLabel
                                }})</Label
                            >
                            <Input
                                id="min_stock"
                                v-model="form.min_stock"
                                type="number"
                                step="0.001"
                                min="0"
                                inputmode="decimal"
                            />
                            <InputError :message="form.errors.min_stock" />
                        </div>
                        <label
                            class="flex items-center gap-2 self-end pb-2 text-sm"
                        >
                            <Checkbox
                                id="allow_negative_stock"
                                v-model="form.allow_negative_stock"
                            />
                            {{ t('Allow billing when stock shows zero') }}
                        </label>
                        <label
                            v-if="has('batches') || form.track_batches"
                            class="flex items-start gap-2 text-sm sm:col-span-2"
                        >
                            <Checkbox
                                id="track_batches"
                                v-model="form.track_batches"
                                class="mt-0.5"
                            />
                            <span class="grid gap-0.5"
                                ><span class="font-semibold">{{
                                    t('Keep batch and expiry')
                                }}</span
                                ><span class="text-xs text-muted-foreground">{{
                                    t(
                                        'Purchases ask for the batch and expiry date. Bills sell the nearest expiry first and never expired stock.',
                                    )
                                }}</span></span
                            >
                        </label>
                        <InputError
                            class="sm:col-span-2"
                            :message="form.errors.track_batches"
                        />
                    </template>
                    <div class="grid gap-1.5">
                        <Label for="secondary_unit_id"
                            >{{ t('Also bought in') }}
                            <span class="text-muted-foreground"
                                >({{ t('optional') }})</span
                            ></Label
                        >
                        <select
                            id="secondary_unit_id"
                            v-model="form.secondary_unit_id"
                            :class="selectClass"
                        >
                            <option value="">{{ t('None') }}</option>
                            <option
                                v-for="u in units.filter(
                                    (x) => x.id !== form.unit_id,
                                )"
                                :key="u.id"
                                :value="u.id"
                            >
                                {{ u.name }} ({{ u.short_name }})
                            </option>
                        </select>
                        <InputError :message="form.errors.secondary_unit_id" />
                    </div>
                    <div v-if="form.secondary_unit_id" class="grid gap-1.5">
                        <Label for="secondary_unit_factor">{{
                            t('1 :big = how many :small?', {
                                big:
                                    units.find(
                                        (u) => u.id === form.secondary_unit_id,
                                    )?.short_name ?? '',
                                small: unitLabel,
                            })
                        }}</Label>
                        <Input
                            id="secondary_unit_factor"
                            v-model="form.secondary_unit_factor"
                            type="number"
                            step="0.0001"
                            min="0"
                            inputmode="decimal"
                            placeholder="12"
                            :disabled="stocked && !!product?.prices_per_pack"
                        />
                        <InputError
                            :message="form.errors.secondary_unit_factor"
                        />
                    </div>
                    <fieldset
                        v-if="hasPack"
                        class="grid gap-1.5 sm:col-span-2"
                        :disabled="stocked"
                    >
                        <legend class="mb-1.5 text-sm font-medium">
                            {{ t('Prices are for') }}
                        </legend>
                        <div class="flex flex-wrap gap-4 text-sm">
                            <label class="flex items-center gap-2">
                                <input
                                    v-model="form.prices_per_pack"
                                    type="radio"
                                    name="prices_per_pack"
                                    :value="true"
                                />
                                {{
                                    t('1 :pack (as printed on the pack)', {
                                        pack: packLabel,
                                    })
                                }}
                            </label>
                            <label class="flex items-center gap-2">
                                <input
                                    v-model="form.prices_per_pack"
                                    type="radio"
                                    name="prices_per_pack"
                                    :value="false"
                                />
                                {{ t('1 :unit', { unit: unitLabel }) }}
                            </label>
                        </div>
                        <p class="text-xs text-muted-foreground">
                            {{
                                stocked
                                    ? t('Fixed: this item already has stock.')
                                    : t(
                                          'Loose :unit are billed at their share of the :pack price, rounded down.',
                                          { unit: unitLabel, pack: packLabel },
                                      )
                            }}
                        </p>
                        <InputError :message="form.errors.prices_per_pack" />
                    </fieldset>
                </section>

                <!-- More -->
                <section
                    class="grid gap-4 rounded-xl border bg-card p-5 shadow-xs sm:grid-cols-2"
                >
                    <h2 class="font-bold sm:col-span-2">{{ t('More') }}</h2>
                    <div v-if="!isService" class="grid gap-1.5">
                        <Label for="barcode">{{ t('Barcode') }}</Label>
                        <Input
                            id="barcode"
                            v-model="form.barcode"
                            inputmode="numeric"
                            :placeholder="t('Scan or type')"
                        />
                        <InputError :message="form.errors.barcode" />
                    </div>
                    <div
                        v-if="!isService && (has('scale') || form.scale_code)"
                        class="grid gap-1.5"
                    >
                        <Label for="scale_code">{{
                            t('Weighing scale code')
                        }}</Label>
                        <Input
                            id="scale_code"
                            v-model="form.scale_code"
                            inputmode="numeric"
                            maxlength="6"
                            :placeholder="t('Only for items sold by weight')"
                        />
                        <InputError :message="form.errors.scale_code" />
                    </div>
                    <label
                        class="flex items-center gap-2 self-end pb-2 text-sm"
                    >
                        <Checkbox id="is_active" v-model="form.is_active" />
                        {{ t('Active (untick to hide from billing)') }}
                    </label>
                    <div class="grid gap-1.5 sm:col-span-2">
                        <Label for="description">{{ t('Notes') }}</Label>
                        <textarea
                            id="description"
                            v-model="form.description"
                            rows="2"
                            class="rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                        />
                    </div>
                </section>
            </div>

            <aside class="flex flex-col gap-6">
                <section
                    v-if="!inGroup"
                    class="flex flex-col gap-3 rounded-xl border bg-card p-5 shadow-xs"
                >
                    <h2 class="font-bold">{{ t('Photo') }}</h2>
                    <div
                        class="flex aspect-square items-center justify-center overflow-hidden rounded-lg border bg-muted"
                    >
                        <img
                            v-if="preview"
                            :src="preview"
                            :alt="form.name"
                            class="size-full object-cover"
                        />
                        <ImageOff
                            v-else
                            class="size-10 text-muted-foreground"
                        />
                    </div>
                    <div class="grid grid-cols-2 gap-2">
                        <label
                            class="flex cursor-pointer items-center justify-center gap-1.5 rounded-md border px-3 py-2 text-sm font-semibold hover:bg-muted"
                        >
                            <ImagePlus class="size-4" />{{ t('Choose') }}
                            <input
                                type="file"
                                accept="image/*"
                                class="sr-only"
                                @change="onImage"
                            />
                        </label>
                        <label
                            class="flex cursor-pointer items-center justify-center gap-1.5 rounded-md border px-3 py-2 text-sm font-semibold hover:bg-muted"
                        >
                            <Camera class="size-4" />{{ t('Camera') }}
                            <input
                                type="file"
                                accept="image/*"
                                capture="environment"
                                class="sr-only"
                                @change="onImage"
                            />
                        </label>
                    </div>
                    <Button
                        v-if="preview"
                        type="button"
                        variant="ghost"
                        size="sm"
                        @click="removeImage"
                        ><X class="size-4" />{{ t('Remove photo') }}</Button
                    >
                    <p class="text-xs text-muted-foreground">
                        {{
                            t(
                                'Photos are shrunk on your device to under 500 KB before upload.',
                            )
                        }}
                    </p>
                    <InputError :message="imageError ?? form.errors.image" />
                </section>

                <section
                    v-if="isEdit"
                    class="flex flex-col gap-3 rounded-xl border border-saffron/40 bg-saffron/5 p-5"
                >
                    <h2 class="flex items-center gap-2 font-bold">
                        <Store class="size-4 text-saffron" />{{
                            t('Price at this store')
                        }}
                    </h2>
                    <p class="text-xs text-muted-foreground">
                        {{
                            t(
                                'Leave empty to use the price above. Only this store changes.',
                            )
                        }}
                    </p>
                    <div class="grid gap-1.5">
                        <Label for="store_price">{{
                            t('Selling price here')
                        }}</Label>
                        <Input
                            id="store_price"
                            v-model="storeForm.selling_price"
                            type="number"
                            step="0.01"
                            min="0"
                            inputmode="decimal"
                            :placeholder="String(product!.selling_price ?? '')"
                        />
                        <InputError :message="storeForm.errors.selling_price" />
                    </div>
                    <div class="grid gap-1.5">
                        <Label for="store_min">{{
                            t('Warn me below (this store)')
                        }}</Label>
                        <Input
                            id="store_min"
                            v-model="storeForm.min_stock"
                            type="number"
                            step="0.001"
                            min="0"
                            inputmode="decimal"
                            :placeholder="String(product!.min_stock ?? '')"
                        />
                    </div>
                    <Button
                        type="button"
                        variant="outline"
                        :disabled="storeForm.processing"
                        @click="saveStore"
                        >{{ t('Save store price') }}</Button
                    >
                </section>

                <section
                    v-if="isEdit && history && history.length"
                    class="flex flex-col gap-3 rounded-xl border bg-card p-5 shadow-xs"
                >
                    <h2 class="flex items-center gap-2 font-bold">
                        <History class="size-4" />{{ t('Price history') }}
                    </h2>
                    <ol class="flex flex-col gap-2 text-sm">
                        <li
                            v-for="h in history"
                            :key="h.id"
                            class="border-l-2 pl-3"
                            :class="
                                h.storeId ? 'border-saffron' : 'border-primary'
                            "
                        >
                            <span class="font-semibold">{{
                                t(fieldLabel[h.field] ?? h.field)
                            }}</span>
                            {{ formatMoney(h.old, locale) }} →
                            <span class="font-semibold">{{
                                formatMoney(h.new, locale)
                            }}</span>
                            <span class="block text-xs text-muted-foreground"
                                >{{ when(h.at) }} ·
                                {{ t(sourceLabel[h.source] ?? h.source)
                                }}<template v-if="h.by"> · {{ h.by }}</template
                                ><template v-if="h.storeId">
                                    · {{ t('this store') }}</template
                                ></span
                            >
                        </li>
                    </ol>
                </section>
            </aside>
        </div>
    </form>

    <Dialog :open="!!quickAdd" @update:open="(v) => !v && (quickAdd = null)">
        <DialogContent class="sm:max-w-sm">
            <DialogHeader>
                <DialogTitle>{{
                    quickAdd === 'categories'
                        ? t('New category')
                        : t('New brand')
                }}</DialogTitle>
            </DialogHeader>
            <form class="flex flex-col gap-3" @submit.prevent="saveQuick">
                <Label for="quick-name" class="sr-only">{{ t('Name') }}</Label>
                <Input
                    id="quick-name"
                    v-model="quickForm.name"
                    required
                    autofocus
                    :placeholder="t('Name')"
                />
                <InputError :message="quickForm.errors.name" />
                <DialogFooter>
                    <Button type="submit" :disabled="quickForm.processing">{{
                        t('Add')
                    }}</Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
