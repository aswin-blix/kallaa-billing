<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useBusiness } from '@/composables/useBusiness';
import { useTrans } from '@/composables/useTrans';
import { edit, update } from '@/routes/bill-settings';

const props = defineProps<{
    settings: {
        name: string;
        gstin: string | null;
        upi_id: string | null;
        receipt_width: number;
        receipt_footer: string | null;
        scale_prefix: string;
        scale_item_digits: number;
        scale_value: 'weight' | 'price';
        drug_licence_no: string | null;
        drug_licence_valid_until: string | null;
        pharmacist_name: string | null;
        pharmacist_reg_no: string | null;
    };
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Bill settings', href: edit() }] },
});

const { t } = useTrans();
const { has } = useBusiness();
const form = useForm({
    upi_id: props.settings.upi_id ?? '',
    receipt_width: props.settings.receipt_width,
    receipt_footer: props.settings.receipt_footer ?? '',
    scale_prefix: props.settings.scale_prefix,
    scale_item_digits: props.settings.scale_item_digits,
    scale_value: props.settings.scale_value,
    drug_licence_no: props.settings.drug_licence_no ?? '',
    drug_licence_valid_until: props.settings.drug_licence_valid_until ?? '',
    pharmacist_name: props.settings.pharmacist_name ?? '',
    pharmacist_reg_no: props.settings.pharmacist_reg_no ?? '',
});

const example = () => {
    const valueDigits =
        12 - form.scale_prefix.length - Number(form.scale_item_digits);
    return `${form.scale_prefix}${'1'.padStart(Number(form.scale_item_digits), '0')}${'1250'.padStart(Math.max(valueDigits, 0), '0')}C`;
};

function save(): void {
    form.put(update().url, { preserveScroll: true });
}
</script>

<template>
    <Head :title="t('Bill settings')" />

    <form
        class="mx-auto flex w-full max-w-3xl flex-col gap-5 p-4 md:p-6"
        @submit.prevent="save"
    >
        <header>
            <h1 class="text-2xl font-extrabold tracking-tight">
                {{ t('Bill settings') }}
            </h1>
            <p class="text-sm text-muted-foreground">
                {{ settings.name }} ·
                {{
                    settings.gstin
                        ? t('GST registered: bills are tax invoices.')
                        : t('No GSTIN: bills are bills of supply.')
                }}
            </p>
        </header>

        <section
            class="grid gap-4 rounded-xl border bg-card p-5 shadow-xs sm:grid-cols-2"
        >
            <h2 class="font-bold sm:col-span-2">
                {{ t('Payments and receipt') }}
            </h2>
            <div class="grid gap-1.5">
                <Label for="upi_id">{{ t('Store UPI ID') }}</Label>
                <Input
                    id="upi_id"
                    v-model="form.upi_id"
                    placeholder="shopname@okaxis"
                />
                <p class="text-xs text-muted-foreground">
                    {{
                        t(
                            'Shows a QR code with the amount when the customer pays by UPI.',
                        )
                    }}
                </p>
                <InputError :message="form.errors.upi_id" />
            </div>
            <div class="grid gap-1.5">
                <Label for="receipt_width">{{
                    t('Receipt printer paper')
                }}</Label>
                <select
                    id="receipt_width"
                    v-model.number="form.receipt_width"
                    class="h-9 rounded-md border border-input bg-card px-3 text-sm"
                >
                    <option :value="80">80 mm (3 inch)</option>
                    <option :value="58">58 mm (2 inch)</option>
                </select>
            </div>
            <div class="grid gap-1.5 sm:col-span-2">
                <Label for="receipt_footer">{{ t('Receipt footer') }}</Label>
                <Input
                    id="receipt_footer"
                    v-model="form.receipt_footer"
                    maxlength="200"
                    :placeholder="t('Thank you! Visit again.')"
                />
                <InputError :message="form.errors.receipt_footer" />
            </div>
        </section>

        <section
            v-if="has('drugs') || settings.drug_licence_no"
            class="grid gap-4 rounded-xl border bg-card p-5 shadow-xs sm:grid-cols-2"
            data-test="drug-licence"
        >
            <div class="sm:col-span-2">
                <h2 class="font-bold">{{ t('Drug licence') }}</h2>
                <p class="text-sm text-muted-foreground">
                    {{
                        t(
                            'The law asks for the licence number on every bill for medicines.',
                        )
                    }}
                </p>
            </div>
            <div class="grid gap-1.5 sm:col-span-2">
                <Label for="drug_licence_no">{{ t('Drug licence no.') }}</Label>
                <Input
                    id="drug_licence_no"
                    v-model="form.drug_licence_no"
                    maxlength="120"
                    placeholder="TN-05-20-00123, TN-05-21-00123"
                />
                <p class="text-xs text-muted-foreground">
                    {{
                        t(
                            'Type it as it should print. If you have two numbers, put a comma between them.',
                        )
                    }}
                </p>
                <InputError :message="form.errors.drug_licence_no" />
            </div>
            <div class="grid gap-1.5">
                <Label for="drug_licence_valid_until">{{
                    t('Licence valid until')
                }}</Label>
                <Input
                    id="drug_licence_valid_until"
                    v-model="form.drug_licence_valid_until"
                    type="date"
                />
                <p class="text-xs text-muted-foreground">
                    {{ t('You get a reminder 60 days before this date.') }}
                </p>
                <InputError :message="form.errors.drug_licence_valid_until" />
            </div>
            <div class="hidden sm:block"></div>
            <div class="grid gap-1.5">
                <Label for="pharmacist_name">{{
                    t('Registered pharmacist')
                }}</Label>
                <Input
                    id="pharmacist_name"
                    v-model="form.pharmacist_name"
                    maxlength="120"
                />
                <InputError :message="form.errors.pharmacist_name" />
            </div>
            <div class="grid gap-1.5">
                <Label for="pharmacist_reg_no">{{
                    t('Pharmacist registration no.')
                }}</Label>
                <Input
                    id="pharmacist_reg_no"
                    v-model="form.pharmacist_reg_no"
                    maxlength="40"
                />
                <InputError :message="form.errors.pharmacist_reg_no" />
            </div>
        </section>

        <section
            v-if="has('scale')"
            class="grid gap-4 rounded-xl border bg-card p-5 shadow-xs sm:grid-cols-3"
        >
            <div class="sm:col-span-3">
                <h2 class="font-bold">{{ t('Weighing scale labels') }}</h2>
                <p class="text-sm text-muted-foreground">
                    {{
                        t(
                            'Match these to your scale. Give each loose item a scale code on its product page.',
                        )
                    }}
                </p>
            </div>
            <div class="grid gap-1.5">
                <Label for="scale_prefix">{{ t('Label starts with') }}</Label>
                <Input
                    id="scale_prefix"
                    v-model="form.scale_prefix"
                    inputmode="numeric"
                    maxlength="2"
                />
                <InputError :message="form.errors.scale_prefix" />
            </div>
            <div class="grid gap-1.5">
                <Label for="scale_item_digits">{{
                    t('Item code digits')
                }}</Label>
                <select
                    id="scale_item_digits"
                    v-model.number="form.scale_item_digits"
                    class="h-9 rounded-md border border-input bg-card px-3 text-sm"
                >
                    <option :value="4">4</option>
                    <option :value="5">5</option>
                    <option :value="6">6</option>
                </select>
            </div>
            <div class="grid gap-1.5">
                <Label for="scale_value">{{ t('Label carries') }}</Label>
                <select
                    id="scale_value"
                    v-model="form.scale_value"
                    class="h-9 rounded-md border border-input bg-card px-3 text-sm"
                >
                    <option value="weight">{{ t('Weight in grams') }}</option>
                    <option value="price">{{ t('Price in paise') }}</option>
                </select>
            </div>
            <p class="font-mono text-xs text-muted-foreground sm:col-span-3">
                {{ t('Example') }}: {{ example() }} →
                {{
                    form.scale_value === 'weight'
                        ? t('item 1, 1.250 kg')
                        : t('item 1, ₹12.50')
                }}
            </p>
        </section>

        <div>
            <Button
                type="submit"
                :disabled="form.processing"
                data-test="save-bill-settings"
                >{{ t('Save') }}</Button
            >
        </div>
    </form>
</template>
