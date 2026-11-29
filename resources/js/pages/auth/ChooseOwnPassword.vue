<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import InputError from '@/components/InputError.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTrans } from '@/composables/useTrans';
import { update } from '@/routes/own-password';

defineOptions({
    layout: {
        title: 'Choose your own password',
        description: 'Kallaa support set a password for you',
    },
});

defineProps<{ resetOn: string }>();

const { t } = useTrans();
</script>

<template>
    <Head :title="t('Choose your own password')" />

    <p
        class="mb-6 rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:border-amber-500/40 dark:bg-amber-500/10 dark:text-amber-200"
        data-test="reset-notice"
    >
        {{
            t(
                'Kallaa support reset this password on :date. Choose a new one that only you know before you continue.',
                { date: resetOn },
            )
        }}
    </p>

    <Form
        v-bind="update.form()"
        :reset-on-success="['password', 'password_confirmation']"
        v-slot="{ errors, processing }"
    >
        <div class="grid gap-6">
            <div class="grid gap-2">
                <Label for="password">{{ t('New password') }}</Label>
                <PasswordInput
                    id="password"
                    name="password"
                    autocomplete="new-password"
                    autofocus
                />
                <InputError :message="errors.password" />
            </div>

            <div class="grid gap-2">
                <Label for="password_confirmation">{{
                    t('Confirm password')
                }}</Label>
                <PasswordInput
                    id="password_confirmation"
                    name="password_confirmation"
                    autocomplete="new-password"
                />
                <InputError :message="errors.password_confirmation" />
            </div>

            <Button
                type="submit"
                class="w-full"
                :disabled="processing"
                data-test="save-own-password"
            >
                <Spinner v-if="processing" />
                {{ t('Save my password') }}
            </Button>
        </div>
    </Form>
</template>
