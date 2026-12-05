<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTrans } from '@/composables/useTrans';

/**
 * What kind of medicine a product is (Phase 12G): schedule, maker, composition, narcotic.
 * Used on the product form and on the page of a product with sizes (the sizes share all four).
 */
defineProps<{
    schedules: string[];
    errors: Partial<Record<string, string>>;
    disabled?: boolean;
}>();
const schedule = defineModel<string>('schedule', { required: true });
const manufacturer = defineModel<string>('manufacturer', { required: true });
const composition = defineModel<string>('composition', { required: true });
const narcotic = defineModel<boolean>('narcotic', { required: true });

const { t } = useTrans();

const hints: Record<string, string> = {
    H: 'Sold only on a prescription.',
    H1: 'Sold only on a prescription, and kept in a separate register.',
    X: 'Sold only on a prescription, which the shop keeps. Has its own register.',
    C: 'Injections, vaccines, insulin and the like.',
};
</script>

<template>
    <div class="grid content-start gap-1.5">
        <Label for="drug_schedule">{{ t('Schedule') }}</Label>
        <select
            id="drug_schedule"
            v-model="schedule"
            :disabled="disabled"
            class="h-9 rounded-md border border-input bg-card px-3 text-sm disabled:opacity-60"
            data-test="drug-schedule"
        >
            <option value="">{{ t('No schedule') }}</option>
            <option v-for="s in schedules" :key="s" :value="s">
                {{ t('Schedule :s', { s }) }}
            </option>
        </select>
        <p class="text-xs text-muted-foreground">
            {{
                schedule && hints[schedule]
                    ? t(hints[schedule])
                    : t(
                          'Printed on the strip or box. Leave as it is for medicines sold freely.',
                      )
            }}
        </p>
        <InputError :message="errors.drug_schedule" />
    </div>
    <div class="grid content-start gap-1.5">
        <Label for="manufacturer">{{ t('Made by') }}</Label>
        <Input
            id="manufacturer"
            v-model="manufacturer"
            :disabled="disabled"
            maxlength="120"
            placeholder="Cipla Ltd"
        />
        <InputError :message="errors.manufacturer" />
    </div>
    <div class="grid gap-1.5 sm:col-span-2">
        <Label for="composition">{{ t('Composition (salt)') }}</Label>
        <Input
            id="composition"
            v-model="composition"
            :disabled="disabled"
            maxlength="200"
            placeholder="Paracetamol 500 mg"
        />
        <p class="text-xs text-muted-foreground">
            {{
                t(
                    'Typing the salt in the bill search finds every medicine that has it.',
                )
            }}
        </p>
        <InputError :message="errors.composition" />
    </div>
    <label class="flex items-start gap-2 text-sm sm:col-span-2">
        <input
            id="is_narcotic"
            v-model="narcotic"
            type="checkbox"
            :disabled="disabled"
            class="mt-0.5 size-4 rounded border-input"
        />
        <span>
            {{ t('Narcotic or psychotropic (NDPS)') }}
            <span class="block text-xs text-muted-foreground">{{
                t('Kept in the narcotic register.')
            }}</span>
        </span>
    </label>
</template>
