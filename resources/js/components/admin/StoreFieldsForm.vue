<script setup lang="ts">
import { ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTrans } from '@/composables/useTrans';
import { suggestCodes } from '@/lib/admin';
import type { StoreFields } from '@/lib/admin';

/** Store fields for the admin forms. Suggests login code and prefix from the name until edited. */
const props = withDefaults(
    defineProps<{
        errors: Record<string, string | undefined>;
        prefix?: string;
        prefixLocked?: boolean;
        suggest?: boolean;
    }>(),
    { prefix: '', prefixLocked: false, suggest: true },
);
const store = defineModel<StoreFields>({ required: true });
const { t } = useTrans();

const touched = ref(false);
watch(
    () => store.value.name,
    (name) => {
        if (!props.suggest || touched.value) return;
        const s = suggestCodes(name);
        store.value.login_code = s.login;
        store.value.invoice_prefix = s.prefix;
    },
);
const err = (k: string) => props.errors[`${props.prefix}${k}`];
</script>

<template>
    <div class="grid gap-4 sm:grid-cols-2">
        <div class="grid gap-1.5 sm:col-span-2">
            <Label :for="`${prefix}name`">{{ t('Store name') }}</Label>
            <Input
                :id="`${prefix}name`"
                v-model="store.name"
                data-test="store-name"
            />
            <InputError :message="err('name')" />
        </div>
        <div class="grid gap-1.5">
            <Label :for="`${prefix}login_code`">{{
                t('Store login code')
            }}</Label>
            <Input
                :id="`${prefix}login_code`"
                v-model="store.login_code"
                class="font-mono uppercase"
                data-test="store-login-code"
                @input="touched = true"
            />
            <p class="text-xs text-muted-foreground">
                {{
                    t(
                        'Managers type this with their username. 3–12 letters or digits, unique.',
                    )
                }}
            </p>
            <InputError :message="err('login_code')" />
        </div>
        <div class="grid gap-1.5">
            <Label :for="`${prefix}invoice_prefix`">{{
                t('Bill number prefix')
            }}</Label>
            <Input
                :id="`${prefix}invoice_prefix`"
                v-model="store.invoice_prefix"
                class="font-mono uppercase"
                maxlength="3"
                :disabled="prefixLocked"
                data-test="store-prefix"
                @input="touched = true"
            />
            <p class="text-xs text-muted-foreground">
                {{
                    prefixLocked
                        ? t('Locked: this store already has numbered bills.')
                        : t('1–3 characters, e.g. SK1 → bills SK1A/2627/0001.')
                }}
            </p>
            <InputError :message="err('invoice_prefix')" />
        </div>
        <div class="grid gap-1.5">
            <Label :for="`${prefix}name_ta`">{{ t('Name in Tamil') }}</Label>
            <Input :id="`${prefix}name_ta`" v-model="store.name_ta" lang="ta" />
        </div>
        <div class="grid gap-1.5">
            <Label :for="`${prefix}gstin`">{{ t('GSTIN') }}</Label>
            <Input
                :id="`${prefix}gstin`"
                v-model="store.gstin"
                class="font-mono uppercase"
                maxlength="15"
            />
            <InputError :message="err('gstin')" />
        </div>
        <div class="grid gap-1.5 sm:col-span-2">
            <Label :for="`${prefix}address`">{{ t('Address') }}</Label>
            <Input :id="`${prefix}address`" v-model="store.address" />
        </div>
        <div class="grid gap-1.5">
            <Label :for="`${prefix}city`">{{ t('City') }}</Label>
            <Input :id="`${prefix}city`" v-model="store.city" />
        </div>
        <div class="grid gap-1.5">
            <Label :for="`${prefix}pincode`">{{ t('Pincode') }}</Label>
            <Input
                :id="`${prefix}pincode`"
                v-model="store.pincode"
                inputmode="numeric"
                maxlength="6"
            />
            <InputError :message="err('pincode')" />
        </div>
        <div class="grid gap-1.5">
            <Label :for="`${prefix}state`">{{ t('State') }}</Label>
            <Input :id="`${prefix}state`" v-model="store.state" />
        </div>
        <div class="grid gap-1.5">
            <Label :for="`${prefix}state_code`">{{
                t('GST state code')
            }}</Label>
            <Input
                :id="`${prefix}state_code`"
                v-model="store.state_code"
                inputmode="numeric"
                maxlength="2"
            />
            <InputError :message="err('state_code')" />
        </div>
        <div class="grid gap-1.5">
            <Label :for="`${prefix}phone`">{{ t('Phone') }}</Label>
            <Input
                :id="`${prefix}phone`"
                v-model="store.phone"
                inputmode="tel"
            />
        </div>
    </div>
</template>
