<script setup lang="ts">
/**
 * A product with sizes (Phase 12F): chilli powder in 50 g / 100 g / 1 kg, a tablet in 500 mg / 650 mg.
 * What the sizes share is typed once at the top; each size row keeps its own price, MRP, GST, barcode
 * and stock. Each size is still a product of its own, so billing, stock and GST treat it as before.
 */
import { Head, Link, router, setLayoutProps, useForm } from '@inertiajs/vue3';
import { ImageOff, ImagePlus, Plus, Save, Trash2, X } from '@lucide/vue';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import MedicineFields from '@/components/MedicineFields.vue';
import ProductPicker from '@/components/ProductPicker.vue';
import type { PickedProduct } from '@/components/ProductPicker.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useBusiness } from '@/composables/useBusiness';
import { useTrans } from '@/composables/useTrans';
import { formatQuantity } from '@/lib/format';
import { resizeImage } from '@/lib/image';
import {
    attach,
    destroy,
    store as storeGroup,
    update as updateGroup,
} from '@/routes/product-groups';
import { edit as editProduct, index } from '@/routes/products';

type Option = { id: string; name: string };
type UnitOption = {
    id: string;
    name: string;
    short_name: string;
    decimals: number;
};
type SizeRow = {
    id: string | null;
    option1_value: string;
    option2_value: string;
    code: string;
    barcode: string;
    unit_id: string;
    purchase_price: string;
    selling_price: string;
    mrp: string;
    gst_rate: string;
    hsn: string;
    min_stock: string;
    is_active: boolean;
    stock?: string;
    name?: string;
};

const props = defineProps<{
    group: {
        id: string;
        name: string;
        name_ta: string | null;
        category_id: string | null;
        brand_id: string | null;
        drug_schedule?: string | null;
        manufacturer?: string | null;
        composition?: string | null;
        is_narcotic?: boolean;
        option1_name: string;
        option2_name: string | null;
        image_url: string | null;
        price_includes_tax: boolean;
        track_stock: boolean;
        track_batches?: boolean;
        is_highlighted: boolean;
    } | null;
    sizes: SizeRow[];
    from: {
        id: string;
        name: string;
        name_ta: string | null;
        category_id: string | null;
        brand_id: string | null;
        drug_schedule?: string | null;
        manufacturer?: string | null;
        composition?: string | null;
        is_narcotic?: boolean;
        unit_id: string;
        gst_rate: string;
        hsn: string | null;
        price_includes_tax: boolean;
        track_stock: boolean;
        track_batches?: boolean;
        is_highlighted: boolean;
    } | null;
    categories: (Option & { parent_id: string | null })[];
    brands: Option[];
    units: UnitOption[];
    gstRates: string[];
    drugSchedules: string[];
    optionNames: string[];
    maxSizes: number;
}>();

const { t } = useTrans();
const isEdit = computed(() => props.group !== null);

setLayoutProps({
    breadcrumbs: [
        { title: 'Products', href: index() },
        {
            title: props.group?.name ?? 'New product with sizes',
            href: index(),
        },
    ],
});

const pcs =
    props.units.find((u) => u.short_name === 'pcs')?.id ??
    props.units[0]?.id ??
    '';
const { has } = useBusiness();
const start = props.group ?? props.from;

function blankRow(): SizeRow {
    const last = form.sizes[form.sizes.length - 1];
    return {
        id: null,
        option1_value: '',
        option2_value: '',
        code: '',
        barcode: '',
        unit_id: last?.unit_id ?? props.from?.unit_id ?? pcs,
        purchase_price: '',
        selling_price: '',
        mrp: '',
        gst_rate: last?.gst_rate ?? props.from?.gst_rate ?? '0',
        hsn: last?.hsn ?? props.from?.hsn ?? '',
        min_stock: '0',
        is_active: true,
    };
}

const form = useForm({
    name: props.group?.name ?? props.from?.name ?? '',
    name_ta: props.group?.name_ta ?? props.from?.name_ta ?? '',
    category_id: start?.category_id ?? '',
    brand_id: start?.brand_id ?? '',
    drug_schedule: start?.drug_schedule ?? '',
    manufacturer: start?.manufacturer ?? '',
    composition: start?.composition ?? '',
    is_narcotic: start?.is_narcotic ?? false,
    option1_name: props.group?.option1_name ?? 'Size',
    option2_name: props.group?.option2_name ?? '',
    price_includes_tax: start?.price_includes_tax ?? true,
    track_stock: start?.track_stock ?? true,
    track_batches: start?.track_batches ?? (!props.group && has('batches')),
    is_highlighted: start?.is_highlighted ?? false,
    image: null as File | null,
    remove_image: false,
    sizes: props.sizes.map((s) => ({
        ...s,
        mrp: s.mrp ?? '',
        hsn: s.hsn ?? '',
    })) as SizeRow[],
    from_product_id: props.from?.id ?? '',
    from_option1_value: '',
    from_option2_value: '',
});
if (!isEdit.value) {
    form.sizes.push(blankRow());
    if (!props.from) form.sizes.push(blankRow());
}

const twoOptions = computed(() => form.option2_name.trim() !== '');
const errors = computed(() => form.errors as Record<string, string>);
const rowError = (i: number, field: string) =>
    errors.value[`sizes.${i}.${field}`];

function addRow(): void {
    if (form.sizes.length < props.maxSizes) form.sizes.push(blankRow());
}
function removeRow(i: number): void {
    form.sizes.splice(i, 1);
}
/** GST rate and HSN are kept per size; this copies the first size's to every size. */
function sameTaxForAll(): void {
    const first = form.sizes[0];
    if (!first) return;
    for (const row of form.sizes) {
        row.gst_rate = first.gst_rate;
        row.hsn = first.hsn;
    }
}

// ---- photo ----
const preview = ref<string | null>(props.group?.image_url ?? null);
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

const fromName = computed(() =>
    [form.name.trim(), form.from_option1_value.trim()]
        .filter(Boolean)
        .join(' '),
);

function submit(): void {
    // Number inputs give numbers, text inputs strings: treat both the same.
    const blank = (v: unknown): string | null => {
        const text = v === null || v === undefined ? '' : String(v).trim();
        return text === '' ? null : text;
    };
    form.transform((data) => ({
        name: data.name,
        name_ta: blank(data.name_ta),
        category_id: blank(data.category_id),
        brand_id: blank(data.brand_id),
        drug_schedule: blank(data.drug_schedule),
        manufacturer: blank(data.manufacturer),
        composition: blank(data.composition),
        is_narcotic: data.is_narcotic ? 1 : 0,
        option1_name: data.option1_name,
        option2_name: blank(data.option2_name),
        price_includes_tax: data.price_includes_tax ? 1 : 0,
        track_stock: data.track_stock ? 1 : 0,
        track_batches: data.track_batches && data.track_stock ? 1 : 0,
        is_highlighted: data.is_highlighted ? 1 : 0,
        image: data.image,
        remove_image: data.remove_image ? 1 : 0,
        sizes: data.sizes.map((s) => ({
            id: s.id,
            option1_value: s.option1_value,
            option2_value: twoOptions.value ? blank(s.option2_value) : null,
            code: blank(s.code),
            barcode: blank(s.barcode),
            unit_id: s.unit_id,
            purchase_price: blank(s.purchase_price),
            selling_price: blank(s.selling_price),
            mrp: blank(s.mrp),
            gst_rate: s.gst_rate,
            hsn: blank(s.hsn),
            min_stock: blank(s.min_stock),
            is_active: s.is_active ? 1 : 0,
        })),
        from_product_id: blank(data.from_product_id),
        from_option1_value: blank(data.from_option1_value),
        from_option2_value: blank(data.from_option2_value),
    }));
    form.post(
        isEdit.value ? updateGroup(props.group!.id).url : storeGroup().url,
        {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                // New rows are products now: take their ids from the page, so saving again updates them.
                form.sizes = props.sizes.map((s) => ({
                    ...s,
                    mrp: s.mrp ?? '',
                    hsn: s.hsn ?? '',
                }));
                form.image = null;
                form.remove_image = false;
            },
        },
    );
}

// ---- add a product that is already in the list ----
const picked = ref<PickedProduct | null>(null);
const attachForm = useForm({ option1_value: '', option2_value: '' });
function addExisting(): void {
    if (!picked.value || !props.group) return;
    attachForm
        .transform((data) => ({
            product_id: picked.value!.id,
            option1_value: data.option1_value,
            option2_value: data.option2_value || null,
        }))
        .post(attach(props.group.id).url, {
            preserveScroll: true,
            onSuccess: () => {
                picked.value = null;
                attachForm.reset();
                form.sizes = props.sizes.map((s) => ({
                    ...s,
                    mrp: s.mrp ?? '',
                    hsn: s.hsn ?? '',
                }));
            },
        });
}

function deleteGroup(): void {
    if (props.group && window.confirm(t('Delete this empty group?'))) {
        router.delete(destroy(props.group.id).url);
    }
}

const selectClass =
    'h-9 w-full rounded-md border border-input bg-transparent px-2 text-sm shadow-xs focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none';
</script>

<template>
    <Head :title="group ? group.name : t('New product with sizes')" />

    <form
        class="mx-auto flex w-full max-w-5xl flex-col gap-6 p-4 md:p-6"
        @submit.prevent="submit"
    >
        <header>
            <h1 class="text-2xl font-extrabold tracking-tight">
                {{ group ? group.name : t('New product with sizes') }}
            </h1>
            <p class="text-sm text-muted-foreground">
                {{
                    t(
                        'Type what the sizes share once. Each size keeps its own price, barcode and stock.',
                    )
                }}
            </p>
        </header>

        <div class="grid gap-6 lg:grid-cols-[1fr_260px]">
            <!-- Shared -->
            <section
                class="grid gap-4 rounded-xl border bg-card p-5 shadow-xs sm:grid-cols-2"
            >
                <h2 class="font-bold sm:col-span-2">
                    {{ t('Same for every size') }}
                </h2>
                <div class="grid gap-1.5 sm:col-span-2">
                    <Label for="name"
                        >{{ t('Name') }}
                        <span class="text-destructive">*</span></Label
                    >
                    <Input
                        id="name"
                        v-model="form.name"
                        maxlength="80"
                        required
                        :placeholder="t('e.g. SAKTHI CHILLI POWDER')"
                        data-test="group-name"
                    />
                    <InputError :message="form.errors.name" />
                </div>
                <div class="grid gap-1.5 sm:col-span-2">
                    <Label for="name_ta">{{ t('Name in Tamil') }}</Label>
                    <Input id="name_ta" v-model="form.name_ta" maxlength="80" />
                    <InputError :message="form.errors.name_ta" />
                </div>
                <div class="grid gap-1.5">
                    <Label for="category_id">{{ t('Category') }}</Label>
                    <select
                        id="category_id"
                        v-model="form.category_id"
                        :class="selectClass"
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
                </div>
                <div class="grid gap-1.5">
                    <Label for="brand_id">{{ t('Brand') }}</Label>
                    <select
                        id="brand_id"
                        v-model="form.brand_id"
                        :class="selectClass"
                    >
                        <option value="">{{ t('None') }}</option>
                        <option v-for="b in brands" :key="b.id" :value="b.id">
                            {{ b.name }}
                        </option>
                    </select>
                </div>
                <div class="grid gap-1.5">
                    <Label for="option1_name">{{
                        t('What are the sizes called?')
                    }}</Label>
                    <Input
                        id="option1_name"
                        v-model="form.option1_name"
                        maxlength="20"
                        list="option-names"
                        required
                    />
                    <span class="flex flex-wrap gap-1">
                        <button
                            v-for="name in optionNames"
                            :key="name"
                            type="button"
                            class="rounded-full border px-2 py-0.5 text-xs"
                            :class="
                                form.option1_name === name
                                    ? 'border-primary bg-primary/10 text-primary'
                                    : ''
                            "
                            @click="form.option1_name = name"
                        >
                            {{ t(name) }}
                        </button>
                    </span>
                    <InputError :message="form.errors.option1_name" />
                </div>
                <div class="grid content-start gap-1.5">
                    <Label for="option2_name">{{
                        t('A second choice (optional), like Colour')
                    }}</Label>
                    <Input
                        id="option2_name"
                        v-model="form.option2_name"
                        maxlength="20"
                        list="option-names"
                    />
                    <InputError :message="form.errors.option2_name" />
                </div>
                <datalist id="option-names">
                    <option v-for="name in optionNames" :key="name">
                        {{ t(name) }}
                    </option>
                </datalist>
                <div class="flex flex-col gap-2 text-sm sm:col-span-2">
                    <label class="flex items-center gap-2">
                        <Checkbox v-model="form.price_includes_tax" />
                        {{ t('Prices include GST') }}
                    </label>
                    <label class="flex items-center gap-2">
                        <Checkbox v-model="form.track_stock" />
                        {{ t('Keep stock') }}
                    </label>
                    <label
                        v-if="
                            form.track_stock &&
                            (has('batches') || form.track_batches)
                        "
                        class="flex items-center gap-2"
                    >
                        <Checkbox v-model="form.track_batches" />
                        {{ t('Keep batch and expiry') }}
                    </label>
                    <InputError :message="form.errors.track_batches" />
                    <label class="flex items-center gap-2">
                        <Checkbox v-model="form.is_highlighted" />
                        {{ t('Show as a tile on the quick billing screen') }}
                    </label>
                </div>
            </section>

            <!-- Photo -->
            <section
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
                    <ImageOff v-else class="size-10 text-muted-foreground" />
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
                    <Button
                        v-if="preview"
                        type="button"
                        variant="outline"
                        @click="removeImage"
                        ><X class="size-4" />{{ t('Remove') }}</Button
                    >
                </div>
                <InputError :message="imageError ?? form.errors.image" />
            </section>
        </div>

        <!-- Medicine details (Phase 12G): the same for every size -->
        <section
            v-if="
                has('drugs') ||
                start?.drug_schedule ||
                start?.manufacturer ||
                start?.composition ||
                start?.is_narcotic
            "
            class="grid gap-4 rounded-xl border bg-card p-5 shadow-xs sm:grid-cols-2"
            data-test="medicine-details"
        >
            <div class="sm:col-span-2">
                <h2 class="font-bold">{{ t('Medicine details') }}</h2>
                <p class="text-sm text-muted-foreground">
                    {{ t('The same for every size.') }}
                </p>
            </div>
            <MedicineFields
                v-model:schedule="form.drug_schedule"
                v-model:manufacturer="form.manufacturer"
                v-model:composition="form.composition"
                v-model:narcotic="form.is_narcotic"
                :schedules="drugSchedules"
                :errors="form.errors"
            />
        </section>

        <!-- Started from an existing product -->
        <section
            v-if="from"
            class="grid gap-3 rounded-xl border border-primary/30 bg-primary/5 p-4 sm:grid-cols-[1fr_auto_auto] sm:items-end"
        >
            <p class="text-sm sm:self-center">
                {{
                    t(':name is already in your list. What size is it?', {
                        name: from.name,
                    })
                }}
                <span v-if="fromName" class="text-muted-foreground"
                    >→ {{ fromName }}</span
                >
            </p>
            <div class="grid gap-1.5">
                <Label for="from_size">{{ t(form.option1_name) }}</Label>
                <Input
                    id="from_size"
                    v-model="form.from_option1_value"
                    class="w-32"
                    maxlength="18"
                    required
                    :placeholder="t('e.g. 100 g')"
                    data-test="from-size"
                />
            </div>
            <div v-if="twoOptions" class="grid gap-1.5">
                <Label for="from_size2">{{ t(form.option2_name) }}</Label>
                <Input
                    id="from_size2"
                    v-model="form.from_option2_value"
                    class="w-32"
                    maxlength="18"
                />
            </div>
            <InputError
                class="sm:col-span-3"
                :message="
                    errors.from_option1_value ??
                    errors.option1_value ??
                    errors.product_id
                "
            />
        </section>

        <!-- Sizes -->
        <section class="flex flex-col gap-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="font-bold">
                    {{ from ? t('Other sizes') : t('Sizes') }}
                </h2>
                <Button
                    v-if="form.sizes.length > 1"
                    type="button"
                    variant="outline"
                    size="sm"
                    @click="sameTaxForAll"
                    >{{ t('Same GST and HSN for all sizes') }}</Button
                >
            </div>
            <InputError :message="form.errors.sizes" />

            <div
                v-for="(row, i) in form.sizes"
                :key="row.id ?? `new-${i}`"
                class="grid grid-cols-2 gap-3 rounded-xl border bg-card p-4 shadow-xs sm:grid-cols-4 lg:grid-cols-8"
                :class="row.is_active ? '' : 'opacity-60'"
                :data-test="`size-row-${i}`"
            >
                <div class="grid gap-1">
                    <Label :for="`size-${i}`" class="text-xs"
                        >{{ t(form.option1_name || 'Size') }}
                        <span class="text-destructive">*</span></Label
                    >
                    <Input
                        :id="`size-${i}`"
                        v-model="row.option1_value"
                        maxlength="18"
                        required
                        :placeholder="t('e.g. 100 g')"
                        :data-test="`size-value-${i}`"
                    />
                    <InputError :message="rowError(i, 'option1_value')" />
                </div>
                <div v-if="twoOptions" class="grid gap-1">
                    <Label :for="`size2-${i}`" class="text-xs"
                        >{{ t(form.option2_name) }}
                        <span class="text-destructive">*</span></Label
                    >
                    <Input
                        :id="`size2-${i}`"
                        v-model="row.option2_value"
                        maxlength="18"
                        required
                    />
                    <InputError :message="rowError(i, 'option2_value')" />
                </div>
                <div class="grid gap-1">
                    <Label :for="`price-${i}`" class="text-xs"
                        >{{ t('Selling price') }}
                        <span class="text-destructive">*</span></Label
                    >
                    <Input
                        :id="`price-${i}`"
                        v-model="row.selling_price"
                        type="number"
                        step="0.01"
                        min="0"
                        inputmode="decimal"
                        required
                        :data-test="`size-price-${i}`"
                    />
                    <InputError :message="rowError(i, 'selling_price')" />
                </div>
                <div class="grid gap-1">
                    <Label :for="`mrp-${i}`" class="text-xs">{{
                        t('MRP')
                    }}</Label>
                    <Input
                        :id="`mrp-${i}`"
                        v-model="row.mrp"
                        type="number"
                        step="0.01"
                        min="0"
                        inputmode="decimal"
                    />
                    <InputError :message="rowError(i, 'mrp')" />
                </div>
                <div class="grid gap-1">
                    <Label :for="`cost-${i}`" class="text-xs">{{
                        t('Purchase price')
                    }}</Label>
                    <Input
                        :id="`cost-${i}`"
                        v-model="row.purchase_price"
                        type="number"
                        step="0.01"
                        min="0"
                        inputmode="decimal"
                    />
                </div>
                <div class="grid gap-1">
                    <Label :for="`gst-${i}`" class="text-xs">{{
                        t('GST %')
                    }}</Label>
                    <select
                        :id="`gst-${i}`"
                        v-model="row.gst_rate"
                        :class="selectClass"
                    >
                        <option v-for="r in gstRates" :key="r" :value="r">
                            {{ r }}%
                        </option>
                    </select>
                </div>
                <div class="grid gap-1">
                    <Label :for="`hsn-${i}`" class="text-xs">{{
                        t('HSN')
                    }}</Label>
                    <Input
                        :id="`hsn-${i}`"
                        v-model="row.hsn"
                        inputmode="numeric"
                        maxlength="8"
                    />
                    <InputError :message="rowError(i, 'hsn')" />
                </div>
                <div class="grid gap-1">
                    <Label :for="`unit-${i}`" class="text-xs">{{
                        t('Sold in')
                    }}</Label>
                    <select
                        :id="`unit-${i}`"
                        v-model="row.unit_id"
                        :class="selectClass"
                    >
                        <option v-for="u in units" :key="u.id" :value="u.id">
                            {{ u.short_name }}
                        </option>
                    </select>
                </div>
                <div class="grid gap-1">
                    <Label :for="`barcode-${i}`" class="text-xs">{{
                        t('Barcode')
                    }}</Label>
                    <Input
                        :id="`barcode-${i}`"
                        v-model="row.barcode"
                        inputmode="numeric"
                        maxlength="32"
                        :placeholder="t('Scan or type')"
                    />
                    <InputError :message="rowError(i, 'barcode')" />
                </div>
                <div class="grid gap-1">
                    <Label :for="`code-${i}`" class="text-xs">{{
                        t('Code')
                    }}</Label>
                    <Input
                        :id="`code-${i}`"
                        v-model="row.code"
                        maxlength="20"
                        :placeholder="t('Automatic')"
                    />
                    <InputError :message="rowError(i, 'code')" />
                </div>
                <div v-if="form.track_stock" class="grid gap-1">
                    <Label :for="`min-${i}`" class="text-xs">{{
                        t('Min stock')
                    }}</Label>
                    <Input
                        :id="`min-${i}`"
                        v-model="row.min_stock"
                        type="number"
                        step="0.001"
                        min="0"
                        inputmode="decimal"
                    />
                </div>
                <div
                    class="col-span-2 flex flex-wrap items-center justify-between gap-2 text-sm sm:col-span-4 lg:col-span-8"
                >
                    <label class="flex items-center gap-2">
                        <Checkbox v-model="row.is_active" />
                        {{ t('Active (untick to hide from billing)') }}
                    </label>
                    <span class="flex items-center gap-3">
                        <span
                            v-if="row.id && form.track_stock"
                            class="text-muted-foreground"
                            >{{ t('Stock') }}
                            {{ formatQuantity(row.stock ?? '0', 0) }}</span
                        >
                        <Link
                            v-if="row.id"
                            :href="editProduct(row.id)"
                            class="font-semibold text-primary"
                            >{{ t('More settings') }}</Link
                        >
                        <Button
                            v-if="!row.id"
                            type="button"
                            variant="ghost"
                            size="sm"
                            :aria-label="t('Remove')"
                            @click="removeRow(i)"
                            ><Trash2 class="size-4"
                        /></Button>
                    </span>
                </div>
            </div>

            <Button
                type="button"
                variant="outline"
                class="self-start"
                :disabled="form.sizes.length >= maxSizes"
                data-test="add-size"
                @click="addRow"
                ><Plus class="size-4" />{{ t('Add a size') }}</Button
            >
        </section>

        <!-- Add a product that is already in the list -->
        <section
            v-if="group"
            class="flex flex-col gap-3 rounded-xl border bg-card p-4 shadow-xs"
        >
            <h2 class="font-bold">
                {{ t('Already have this size as a product?') }}
            </h2>
            <p class="text-sm text-muted-foreground">
                {{
                    t(
                        'Pick it to make it one of these sizes. Its stock and history stay; bills already made keep the name they printed.',
                    )
                }}
            </p>
            <div
                class="grid gap-3 sm:grid-cols-[1fr_auto_auto_auto] sm:items-end"
            >
                <div class="grid gap-1">
                    <ProductPicker
                        v-if="!picked"
                        :placeholder="t('Search the product to add')"
                        @pick="(p) => (picked = p)"
                    />
                    <p
                        v-else
                        class="flex items-center justify-between gap-2 rounded-md border px-3 py-2 text-sm"
                    >
                        <span class="font-semibold">{{ picked.name }}</span>
                        <button
                            type="button"
                            :aria-label="t('Remove')"
                            @click="picked = null"
                        >
                            <X class="size-4" />
                        </button>
                    </p>
                </div>
                <Input
                    v-model="attachForm.option1_value"
                    class="sm:w-32"
                    maxlength="18"
                    :placeholder="t(form.option1_name || 'Size')"
                />
                <Input
                    v-if="group.option2_name"
                    v-model="attachForm.option2_value"
                    class="sm:w-32"
                    maxlength="18"
                    :placeholder="t(group.option2_name)"
                />
                <Button
                    type="button"
                    variant="outline"
                    :disabled="
                        !picked ||
                        !attachForm.option1_value.trim() ||
                        attachForm.processing
                    "
                    @click="addExisting"
                    >{{ t('Add as a size') }}</Button
                >
            </div>
            <InputError
                :message="
                    (attachForm.errors as Record<string, string>).product_id ??
                    attachForm.errors.option1_value ??
                    attachForm.errors.option2_value
                "
            />
        </section>

        <!-- Sticky save bar: above the phone menu. Buttons on the left: pop-up messages appear bottom-right. -->
        <div
            class="sticky bottom-16 z-20 -mx-4 border-t bg-background/95 px-4 py-3 backdrop-blur md:bottom-0 md:-mx-6 md:px-6"
        >
            <div class="flex flex-wrap items-center gap-2">
                <Button
                    type="submit"
                    :disabled="form.processing"
                    data-test="save-group"
                    ><Save class="size-4" />{{ t('Save') }}</Button
                >
                <Button type="button" variant="outline" as-child
                    ><Link :href="index()">{{ t('Back') }}</Link></Button
                >
                <Button
                    v-if="group && !sizes.length"
                    type="button"
                    variant="ghost"
                    class="text-destructive"
                    @click="deleteGroup"
                    >{{ t('Delete group') }}</Button
                >
            </div>
        </div>
    </form>
</template>
