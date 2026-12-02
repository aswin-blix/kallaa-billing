<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import BusinessTypePicker from '@/components/BusinessTypePicker.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { useTrans } from '@/composables/useTrans';
import { edit, update } from '@/routes/business-type';
import type { BusinessTypeOption } from '@/types/tenant';

const props = defineProps<{
    current: string | null;
    options: BusinessTypeOption[];
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Business type', href: edit() }] },
});

const { t } = useTrans();
const form = useForm({ business_type: props.current });

function save(): void {
    form.put(update().url, { preserveScroll: true });
}
</script>

<template>
    <Head :title="t('Business type')" />

    <form
        class="mx-auto flex w-full max-w-4xl flex-col gap-5 p-4 md:p-6"
        @submit.prevent="save"
    >
        <header>
            <h1 class="text-2xl font-extrabold tracking-tight">
                {{ t('What kind of business is this?') }}
            </h1>
            <p class="text-sm text-muted-foreground">
                {{
                    t(
                        'Kallaa shows what your kind of business needs and hides the rest. You can change this at any time; nothing you have entered is lost.',
                    )
                }}
            </p>
        </header>

        <BusinessTypePicker v-model="form.business_type" :options="options" />
        <InputError :message="form.errors.business_type" />

        <div>
            <Button
                type="submit"
                :disabled="form.processing || !form.business_type"
                data-test="save-business-type"
                >{{ t('Save') }}</Button
            >
        </div>
    </form>
</template>
