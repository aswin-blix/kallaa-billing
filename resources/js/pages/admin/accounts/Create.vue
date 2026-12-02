<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { Building2, KeyRound, Shuffle } from '@lucide/vue';
import { computed } from 'vue';
import LicenceFields from '@/components/admin/LicenceFields.vue';
import StoreFieldsForm from '@/components/admin/StoreFieldsForm.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTrans } from '@/composables/useTrans';
import { emptyStore, randomPassword } from '@/lib/admin';
import { create, index, store } from '@/routes/admin/accounts';

const props = defineProps<{
    plans: string[];
    months: number[];
    businessTypes: { value: string; label: string; hint: string }[];
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Accounts', href: index() },
            { title: 'New account', href: create() },
        ],
    },
});

const { t } = useTrans();
const form = useForm({
    account: {
        name: '',
        contact_name: '',
        contact_email: '',
        contact_phone: '',
        business_type: '',
    },
    store: emptyStore(),
    owner: { name: '', email: '', phone: '', password: randomPassword() },
    licence: { plan: props.plans[0] ?? 'standard', months: 12, max_devices: 2 },
});
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);

// The first store usually carries the business name.
function copyName(): void {
    if (!form.store.name) form.store.name = form.account.name;
    if (!form.owner.name) form.owner.name = form.account.contact_name;
    if (!form.owner.phone) form.owner.phone = form.account.contact_phone;
    if (!form.owner.email) form.owner.email = form.account.contact_email;
}

function save(): void {
    form.transform((d) => ({
        ...d,
        account: {
            ...d.account,
            business_type: d.account.business_type || null,
        },
    })).post(store().url, { preserveScroll: true });
}
</script>

<template>
    <Head :title="t('New account')" />

    <div class="mx-auto flex w-full max-w-3xl flex-col gap-6 p-4 pb-28 md:p-6">
        <header>
            <h1
                class="flex items-center gap-2 text-2xl font-extrabold tracking-tight"
            >
                <Building2 class="size-6 text-primary" />{{ t('New account') }}
            </h1>
            <p class="text-sm text-muted-foreground">
                {{
                    t(
                        'Sets up the business, its first store with a licence, and the owner login. Units, payment methods and expense categories are added for them.',
                    )
                }}
            </p>
        </header>

        <section
            class="flex flex-col gap-4 rounded-xl border bg-card p-5 shadow-xs"
        >
            <h2 class="font-bold">1. {{ t('Business') }}</h2>
            <div class="grid gap-4 sm:grid-cols-2">
                <div class="grid gap-1.5 sm:col-span-2">
                    <Label for="account-name">{{ t('Business name') }}</Label>
                    <Input
                        id="account-name"
                        v-model="form.account.name"
                        data-test="account-name"
                        @blur="copyName"
                    />
                    <InputError :message="errors['account.name']" />
                </div>
                <div class="grid gap-1.5">
                    <Label for="contact-name">{{ t('Contact person') }}</Label>
                    <Input
                        id="contact-name"
                        v-model="form.account.contact_name"
                        @blur="copyName"
                    />
                </div>
                <div class="grid gap-1.5">
                    <Label for="contact-phone">{{ t('Contact phone') }}</Label>
                    <Input
                        id="contact-phone"
                        v-model="form.account.contact_phone"
                        inputmode="tel"
                        @blur="copyName"
                    />
                </div>
                <div class="grid gap-1.5 sm:col-span-2">
                    <Label for="contact-email">{{ t('Contact email') }}</Label>
                    <Input
                        id="contact-email"
                        v-model="form.account.contact_email"
                        type="email"
                        @blur="copyName"
                    />
                    <InputError :message="errors['account.contact_email']" />
                </div>
                <div class="grid gap-1.5 sm:col-span-2">
                    <Label for="business-type">{{
                        t('Kind of business')
                    }}</Label>
                    <select
                        id="business-type"
                        v-model="form.account.business_type"
                        class="h-9 rounded-md border border-input bg-card px-3 text-sm"
                    >
                        <option value="">
                            {{ t('Not chosen yet (the owner is asked)') }}
                        </option>
                        <option
                            v-for="o in businessTypes"
                            :key="o.value"
                            :value="o.value"
                        >
                            {{ o.label }}
                        </option>
                    </select>
                    <InputError :message="errors['account.business_type']" />
                </div>
            </div>
        </section>

        <section
            class="flex flex-col gap-4 rounded-xl border bg-card p-5 shadow-xs"
        >
            <h2 class="font-bold">2. {{ t('First store') }}</h2>
            <StoreFieldsForm
                v-model="form.store"
                :errors="errors"
                prefix="store."
            />
        </section>

        <section
            class="flex flex-col gap-4 rounded-xl border bg-card p-5 shadow-xs"
        >
            <h2 class="flex items-center gap-2 font-bold">
                <KeyRound class="size-4 text-primary" />3.
                {{ t('Owner login') }}
            </h2>
            <div class="grid gap-4 sm:grid-cols-2">
                <div class="grid gap-1.5">
                    <Label for="owner-name">{{ t('Name') }}</Label>
                    <Input
                        id="owner-name"
                        v-model="form.owner.name"
                        data-test="owner-name"
                    />
                    <InputError :message="errors['owner.name']" />
                </div>
                <div class="grid gap-1.5">
                    <Label for="owner-phone">{{ t('Mobile') }}</Label>
                    <Input
                        id="owner-phone"
                        v-model="form.owner.phone"
                        inputmode="tel"
                        maxlength="10"
                    />
                    <InputError :message="errors['owner.phone']" />
                </div>
                <div class="grid gap-1.5">
                    <Label for="owner-email">{{ t('Email') }}</Label>
                    <Input
                        id="owner-email"
                        v-model="form.owner.email"
                        type="email"
                        data-test="owner-email"
                    />
                    <InputError :message="errors['owner.email']" />
                </div>
                <div class="grid gap-1.5">
                    <Label for="owner-password">{{
                        t('First password')
                    }}</Label>
                    <div class="flex gap-2">
                        <Input
                            id="owner-password"
                            v-model="form.owner.password"
                            class="font-mono"
                            data-test="owner-password"
                        />
                        <Button
                            type="button"
                            variant="outline"
                            size="icon"
                            :aria-label="t('New password')"
                            @click="form.owner.password = randomPassword()"
                        >
                            <Shuffle class="size-4" />
                        </Button>
                    </div>
                    <p class="text-xs text-muted-foreground">
                        {{
                            t(
                                'Give it to the owner privately. They can change it under Settings.',
                            )
                        }}
                    </p>
                    <InputError :message="errors['owner.password']" />
                </div>
            </div>
        </section>

        <section
            class="flex flex-col gap-4 rounded-xl border bg-card p-5 shadow-xs"
        >
            <h2 class="font-bold">4. {{ t('Licence') }}</h2>
            <LicenceFields
                v-model="form.licence"
                :plans="plans"
                :months="months"
                :errors="errors"
            />
        </section>
    </div>

    <div
        class="sticky bottom-16 z-20 border-t bg-background/95 px-4 py-3 backdrop-blur md:bottom-0 md:px-6"
    >
        <div class="mx-auto flex max-w-3xl justify-end">
            <Button
                :disabled="form.processing"
                data-test="create-account"
                @click="save"
                >{{ t('Create account') }}</Button
            >
        </div>
    </div>
</template>
