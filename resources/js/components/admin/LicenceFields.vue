<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTrans } from '@/composables/useTrans';

/** Plan, length and counter limit for a new store's licence. */
const props = defineProps<{
    plans: string[];
    months: number[];
    errors: Record<string, string | undefined>;
}>();
const licence = defineModel<{
    plan: string;
    months: number;
    max_devices: number;
}>({ required: true });
const { t } = useTrans();
const err = (k: string) => props.errors[`licence.${k}`];
</script>

<template>
    <div class="grid gap-4 sm:grid-cols-3">
        <div class="grid gap-1.5">
            <Label for="licence-plan">{{ t('Plan') }}</Label>
            <select
                id="licence-plan"
                v-model="licence.plan"
                class="h-9 rounded-md border border-input bg-card px-3 text-sm capitalize"
            >
                <option v-for="p in plans" :key="p" :value="p">
                    {{ t(p) }}
                </option>
            </select>
            <InputError :message="err('plan')" />
        </div>
        <div class="grid gap-1.5">
            <Label for="licence-months">{{ t('Licence length') }}</Label>
            <select
                id="licence-months"
                v-model.number="licence.months"
                class="h-9 rounded-md border border-input bg-card px-3 text-sm"
                data-test="licence-months"
            >
                <option v-for="m in months" :key="m" :value="m">
                    {{
                        m === 1
                            ? t('1 month')
                            : t(':count months', { count: m })
                    }}
                </option>
            </select>
            <InputError :message="err('months')" />
        </div>
        <div class="grid gap-1.5">
            <Label for="licence-devices">{{
                t('Billing counters allowed')
            }}</Label>
            <Input
                id="licence-devices"
                v-model.number="licence.max_devices"
                type="number"
                min="1"
                max="50"
                data-test="licence-devices"
            />
            <InputError :message="err('max_devices')" />
        </div>
    </div>
</template>
