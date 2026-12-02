<script setup lang="ts">
import { Head, Link, router, setLayoutProps, useForm } from '@inertiajs/vue3';
import {
    Ban,
    KeyRound,
    Plus,
    RotateCcw,
    Shuffle,
    Store as StoreIcon,
} from '@lucide/vue';
import { computed, ref } from 'vue';
import LicenceFields from '@/components/admin/LicenceFields.vue';
import StoreFieldsForm from '@/components/admin/StoreFieldsForm.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTrans } from '@/composables/useTrans';
import { emptyStore, licenceBadge, randomPassword } from '@/lib/admin';
import { formatDate, formatDateTime } from '@/lib/format';
import {
    index,
    show,
    status as statusRoute,
    update,
} from '@/routes/admin/accounts';
import { password as ownerPassword } from '@/routes/admin/accounts/owners';
import { store as addStoreRoute } from '@/routes/admin/accounts/stores';
import { show as showStore } from '@/routes/admin/stores';

type StoreRow = {
    id: string;
    name: string;
    city: string | null;
    login_code: string;
    invoice_prefix: string;
    is_active: boolean;
    counters: number;
    licence: {
        plan: string;
        expires_on: string;
        days_left: number;
        max_devices: number;
        status: string;
    } | null;
};
type Owner = {
    id: number;
    name: string;
    email: string | null;
    phone: string | null;
    is_active: boolean;
    last_login_at: string | null;
};
type AuditRow = {
    id: string;
    at: string;
    action: string;
    summary: string;
    by: string | null;
};

const props = defineProps<{
    account: {
        id: string;
        name: string;
        contact_name: string | null;
        contact_email: string | null;
        contact_phone: string | null;
        status: string;
        business_type: string | null;
        created_at: string | null;
        staff: number;
    };
    stores: StoreRow[];
    owners: Owner[];
    audit: AuditRow[];
    plans: string[];
    months: number[];
    businessTypes: { value: string; label: string; hint: string }[];
}>();

const { t, locale } = useTrans();

setLayoutProps({
    breadcrumbs: [
        { title: 'Accounts', href: index() },
        { title: props.account.name, href: show(props.account.id) },
    ],
});

const details = useForm({
    name: props.account.name,
    contact_name: props.account.contact_name ?? '',
    contact_email: props.account.contact_email ?? '',
    contact_phone: props.account.contact_phone ?? '',
    business_type: props.account.business_type ?? '',
});
function saveDetails(): void {
    details
        .transform((d) => ({ ...d, business_type: d.business_type || null }))
        .put(update(props.account.id).url, { preserveScroll: true });
}

// Suspend / reactivate
const statusOpen = ref(false);
const statusForm = useForm({ status: '', reason: '' });
const suspended = computed(() => props.account.status === 'suspended');
function changeStatus(): void {
    statusForm.status = suspended.value ? 'active' : 'suspended';
    statusForm.post(statusRoute(props.account.id).url, {
        preserveScroll: true,
        onSuccess: () => {
            statusOpen.value = false;
            statusForm.reset();
        },
    });
}

// Add store
const addOpen = ref(false);
const addForm = useForm({
    store: emptyStore(),
    licence: { plan: props.plans[0] ?? 'standard', months: 12, max_devices: 2 },
});
const addErrors = computed(
    () => addForm.errors as Record<string, string | undefined>,
);
function addStore(): void {
    addForm.post(addStoreRoute(props.account.id).url, { preserveScroll: true });
}

// Owner password
const resetting = ref<Owner | null>(null);
const passwordForm = useForm({ password: '' });
function openReset(o: Owner): void {
    passwordForm.password = randomPassword();
    passwordForm.clearErrors();
    resetting.value = o;
}
function resetPassword(): void {
    if (!resetting.value) return;
    passwordForm.post(
        ownerPassword([props.account.id, resetting.value.id]).url,
        {
            preserveScroll: true,
            onSuccess: () => (resetting.value = null),
        },
    );
}
</script>

<template>
    <Head :title="account.name" />

    <div class="mx-auto flex w-full max-w-6xl flex-col gap-6 p-4 md:p-6">
        <header class="flex flex-wrap items-start justify-between gap-4">
            <div>
                <p class="text-sm text-muted-foreground">{{ t('Account') }}</p>
                <h1
                    class="flex flex-wrap items-center gap-3 text-2xl font-extrabold tracking-tight"
                >
                    {{ account.name }}
                    <span
                        class="rounded-full px-2.5 py-0.5 text-xs font-semibold"
                        :class="
                            suspended
                                ? 'bg-destructive/10 text-destructive'
                                : 'bg-primary/10 text-primary'
                        "
                        >{{ suspended ? t('Suspended') : t('Active') }}</span
                    >
                </h1>
                <p class="text-sm text-muted-foreground">
                    {{
                        stores.length === 1
                            ? t('1 store')
                            : t(':count stores', { count: stores.length })
                    }}
                    ·
                    {{
                        account.staff === 1
                            ? t('1 active login')
                            : t(':count active logins', {
                                  count: account.staff,
                              })
                    }}
                    <template v-if="account.created_at">
                        · {{ t('since') }}
                        {{ formatDate(account.created_at, locale) }}</template
                    >
                </p>
            </div>
            <Button
                :variant="suspended ? 'default' : 'outline'"
                data-test="account-status"
                @click="statusOpen = true"
            >
                <RotateCcw v-if="suspended" class="size-4" /><Ban
                    v-else
                    class="size-4"
                />
                {{ suspended ? t('Reactivate account') : t('Suspend account') }}
            </Button>
        </header>

        <div class="grid gap-6 lg:grid-cols-[3fr_2fr]">
            <section class="flex flex-col gap-3">
                <div class="flex items-center justify-between">
                    <h2 class="font-bold">{{ t('Stores') }}</h2>
                    <Button
                        size="sm"
                        variant="outline"
                        data-test="add-store"
                        @click="addOpen = true"
                    >
                        <Plus class="size-4" />{{ t('Add store') }}
                    </Button>
                </div>
                <Link
                    v-for="s in stores"
                    :key="s.id"
                    :href="showStore(s.id)"
                    class="flex flex-wrap items-center gap-3 rounded-xl border bg-card p-4 shadow-xs hover:border-primary/40"
                >
                    <span
                        class="flex size-10 items-center justify-center rounded-lg bg-secondary text-primary"
                        ><StoreIcon class="size-5"
                    /></span>
                    <span class="grid min-w-0 flex-1">
                        <span class="font-semibold"
                            >{{ s.name
                            }}<span
                                v-if="!s.is_active"
                                class="ml-2 text-xs text-muted-foreground"
                                >({{ t('switched off') }})</span
                            ></span
                        >
                        <span class="text-xs text-muted-foreground">
                            <span class="font-mono">{{ s.login_code }}</span> ·
                            {{ t('prefix') }}
                            <span class="font-mono">{{
                                s.invoice_prefix
                            }}</span>
                            <template v-if="s.city"> · {{ s.city }}</template>
                            ·
                            {{
                                t(':used of :max counters', {
                                    used: s.counters,
                                    max: s.licence?.max_devices ?? 0,
                                })
                            }}
                        </span>
                    </span>
                    <span v-if="s.licence" class="text-right text-xs">
                        <span
                            class="rounded-full px-2 py-0.5 font-semibold"
                            :class="
                                licenceBadge(
                                    s.licence.days_left,
                                    s.licence.status,
                                ).tone
                            "
                            >{{
                                t(
                                    licenceBadge(
                                        s.licence.days_left,
                                        s.licence.status,
                                    ).label,
                                    licenceBadge(
                                        s.licence.days_left,
                                        s.licence.status,
                                    ).values,
                                )
                            }}</span
                        >
                        <span class="mt-1 block text-muted-foreground"
                            >{{ formatDate(s.licence.expires_on, locale) }} ·
                            {{ t(s.licence.plan) }}</span
                        >
                    </span>
                </Link>

                <h2 class="mt-3 font-bold">{{ t('Owner logins') }}</h2>
                <div class="divide-y rounded-xl border bg-card shadow-xs">
                    <div
                        v-for="o in owners"
                        :key="o.id"
                        class="flex flex-wrap items-center gap-3 px-4 py-3 text-sm"
                    >
                        <span class="grid flex-1">
                            <span class="font-semibold">{{ o.name }}</span>
                            <span class="text-xs text-muted-foreground"
                                >{{ o.email
                                }}<template v-if="o.phone">
                                    · {{ o.phone }}</template
                                ></span
                            >
                            <span class="text-xs text-muted-foreground">{{
                                o.last_login_at
                                    ? t('Last login :when', {
                                          when: formatDateTime(
                                              o.last_login_at,
                                              locale,
                                          ),
                                      })
                                    : t('Never logged in')
                            }}</span>
                        </span>
                        <Button
                            size="sm"
                            variant="outline"
                            data-test="reset-owner-password"
                            @click="openReset(o)"
                        >
                            <KeyRound class="size-4" />{{
                                t('Set new password')
                            }}
                        </Button>
                    </div>
                    <p
                        v-if="!owners.length"
                        class="px-4 py-4 text-sm text-muted-foreground"
                    >
                        {{ t('No owner login.') }}
                    </p>
                </div>
            </section>

            <section class="flex flex-col gap-6">
                <div
                    class="flex flex-col gap-3 rounded-xl border bg-card p-4 shadow-xs"
                >
                    <h2 class="font-bold">{{ t('Details') }}</h2>
                    <div class="grid gap-1.5">
                        <Label for="acc-name">{{ t('Business name') }}</Label>
                        <Input id="acc-name" v-model="details.name" />
                        <InputError :message="details.errors.name" />
                    </div>
                    <div class="grid gap-1.5">
                        <Label for="acc-contact">{{
                            t('Contact person')
                        }}</Label>
                        <Input
                            id="acc-contact"
                            v-model="details.contact_name"
                        />
                    </div>
                    <div class="grid gap-1.5">
                        <Label for="acc-phone">{{ t('Contact phone') }}</Label>
                        <Input
                            id="acc-phone"
                            v-model="details.contact_phone"
                            inputmode="tel"
                        />
                    </div>
                    <div class="grid gap-1.5">
                        <Label for="acc-email">{{ t('Contact email') }}</Label>
                        <Input
                            id="acc-email"
                            v-model="details.contact_email"
                            type="email"
                        />
                        <InputError :message="details.errors.contact_email" />
                    </div>
                    <div class="grid gap-1.5">
                        <Label for="acc-type">{{
                            t('Kind of business')
                        }}</Label>
                        <select
                            id="acc-type"
                            v-model="details.business_type"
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
                        <InputError :message="details.errors.business_type" />
                    </div>
                    <Button
                        class="self-end"
                        :disabled="details.processing || !details.isDirty"
                        @click="saveDetails"
                        >{{ t('Save') }}</Button
                    >
                </div>

                <div class="rounded-xl border bg-card shadow-xs">
                    <h2 class="border-b px-4 py-3 font-bold">
                        {{ t('History') }}
                    </h2>
                    <ul v-if="audit.length" class="divide-y text-sm">
                        <li v-for="a in audit" :key="a.id" class="px-4 py-2.5">
                            {{ a.summary }}
                            <span class="block text-xs text-muted-foreground"
                                >{{ formatDateTime(a.at, locale)
                                }}<template v-if="a.by">
                                    · {{ a.by }}</template
                                ></span
                            >
                        </li>
                    </ul>
                    <p v-else class="px-4 py-4 text-sm text-muted-foreground">
                        {{ t('Nothing yet.') }}
                    </p>
                </div>
            </section>
        </div>
    </div>

    <Dialog :open="statusOpen" @update:open="(v) => (statusOpen = v)">
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{
                    suspended
                        ? t('Reactivate :name?', { name: account.name })
                        : t('Suspend :name?', { name: account.name })
                }}</DialogTitle>
                <DialogDescription>
                    {{
                        suspended
                            ? t(
                                  'Everyone in this account can log in and work again.',
                              )
                            : t(
                                  'Nobody in this account can log in until you reactivate it. Their data is kept.',
                              )
                    }}
                </DialogDescription>
            </DialogHeader>
            <div class="grid gap-1.5">
                <Label for="status-reason">{{
                    t('Reason (for the history)')
                }}</Label>
                <Input id="status-reason" v-model="statusForm.reason" />
            </div>
            <DialogFooter>
                <Button variant="outline" @click="statusOpen = false">{{
                    t('Back')
                }}</Button>
                <Button
                    :variant="suspended ? 'default' : 'destructive'"
                    :disabled="statusForm.processing"
                    data-test="confirm-account-status"
                    @click="changeStatus"
                >
                    {{
                        suspended
                            ? t('Reactivate account')
                            : t('Suspend account')
                    }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>

    <Dialog :open="addOpen" @update:open="(v) => (addOpen = v)">
        <DialogContent class="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
            <DialogHeader>
                <DialogTitle>{{
                    t('Add a store to :name', { name: account.name })
                }}</DialogTitle>
                <DialogDescription>{{
                    t(
                        'The store gets its own login code, bill numbers and licence.',
                    )
                }}</DialogDescription>
            </DialogHeader>
            <StoreFieldsForm
                v-model="addForm.store"
                :errors="addErrors"
                prefix="store."
            />
            <LicenceFields
                v-model="addForm.licence"
                :plans="plans"
                :months="months"
                :errors="addErrors"
            />
            <DialogFooter>
                <Button variant="outline" @click="addOpen = false">{{
                    t('Back')
                }}</Button>
                <Button
                    :disabled="addForm.processing"
                    data-test="save-store"
                    @click="addStore"
                    >{{ t('Add store') }}</Button
                >
            </DialogFooter>
        </DialogContent>
    </Dialog>

    <Dialog
        :open="resetting !== null"
        @update:open="(v) => !v && (resetting = null)"
    >
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{
                    t('New password for :name', { name: resetting?.name ?? '' })
                }}</DialogTitle>
                <DialogDescription>{{
                    t(
                        'Copy it now and give it to them privately. It is not shown again.',
                    )
                }}</DialogDescription>
            </DialogHeader>
            <div class="flex gap-2">
                <Input
                    v-model="passwordForm.password"
                    class="font-mono"
                    data-test="new-owner-password"
                />
                <Button
                    type="button"
                    variant="outline"
                    size="icon"
                    :aria-label="t('New password')"
                    @click="passwordForm.password = randomPassword()"
                    ><Shuffle class="size-4"
                /></Button>
            </div>
            <InputError :message="passwordForm.errors.password" />
            <DialogFooter>
                <Button variant="outline" @click="resetting = null">{{
                    t('Back')
                }}</Button>
                <Button
                    :disabled="passwordForm.processing"
                    data-test="confirm-owner-password"
                    @click="resetPassword"
                    >{{ t('Set password') }}</Button
                >
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
