<script setup lang="ts">
import { Head, Link, router, setLayoutProps, useForm } from '@inertiajs/vue3';
import { CalendarPlus, MonitorSmartphone, X } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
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
import { licenceBadge } from '@/lib/admin';
import type { StoreFields } from '@/lib/admin';
import { formatDate, formatDateTime } from '@/lib/format';
import {
    index as accountsIndex,
    show as showAccount,
} from '@/routes/admin/accounts';
import {
    licence as licenceRoute,
    renew,
    show,
    update,
} from '@/routes/admin/stores';
import { revoke } from '@/routes/admin/stores/devices';

type Licence = {
    id: string;
    plan: string;
    starts_on: string;
    expires_on: string;
    days_left: number;
    max_devices: number;
    status: string;
};
type DeviceRow = {
    id: string;
    name: string;
    status: string;
    counter_code: string | null;
    last_seen_at: string | null;
};
type AuditRow = {
    id: string;
    at: string;
    action: string;
    summary: string;
    by: string | null;
};

const props = defineProps<{
    store: StoreFields & {
        id: string;
        is_active: boolean;
        prefix_locked: boolean;
        account: { id: string; name: string; status: string } | null;
    };
    licence: Licence | null;
    devices: DeviceRow[];
    usage: { bills_30d: number; last_bill_at: string | null; staff: number };
    audit: AuditRow[];
    plans: string[];
    months: number[];
}>();

const { t, locale } = useTrans();

setLayoutProps({
    breadcrumbs: [
        { title: 'Accounts', href: accountsIndex() },
        ...(props.store.account
            ? [
                  {
                      title: props.store.account.name,
                      href: showAccount(props.store.account.id),
                  },
              ]
            : []),
        { title: props.store.name, href: show(props.store.id) },
    ],
});

const pick = (s: typeof props.store): StoreFields & { is_active: boolean } => ({
    name: s.name ?? '',
    name_ta: s.name_ta ?? '',
    login_code: s.login_code ?? '',
    invoice_prefix: s.invoice_prefix ?? '',
    gstin: s.gstin ?? '',
    address: s.address ?? '',
    city: s.city ?? '',
    state: s.state ?? '',
    state_code: s.state_code ?? '',
    pincode: s.pincode ?? '',
    phone: s.phone ?? '',
    is_active: s.is_active,
});
const details = useForm(pick(props.store));
const detailErrors = computed(
    () => details.errors as Record<string, string | undefined>,
);
function saveDetails(): void {
    details.put(update(props.store.id).url, { preserveScroll: true });
}

// Renew
const renewForm = useForm({ months: 12, note: '' });
function doRenew(): void {
    renewForm.post(renew(props.store.id).url, {
        preserveScroll: true,
        onSuccess: () => renewForm.reset('note'),
    });
}

// Edit licence
const licenceValues = () => ({
    plan: props.licence?.plan ?? 'standard',
    max_devices: props.licence?.max_devices ?? 2,
    expires_on: props.licence?.expires_on ?? '',
    status: props.licence?.status ?? 'active',
    note: '',
});
const licenceForm = useForm(licenceValues());
// A renewal (or any save) changes the licence: start the form from the new values,
// so an old expiry date can never be saved back over it.
watch(
    () => props.licence,
    () => {
        licenceForm.defaults(licenceValues());
        licenceForm.reset();
    },
);
function saveLicence(): void {
    licenceForm
        .transform((data) => ({
            ...data,
            // Only send the date when it was changed here.
            expires_on:
                data.expires_on !== props.licence?.expires_on
                    ? data.expires_on
                    : null,
        }))
        .put(licenceRoute(props.store.id).url, { preserveScroll: true });
}

const revoking = ref<DeviceRow | null>(null);
function doRevoke(): void {
    if (!revoking.value) return;
    router.post(
        revoke([props.store.id, revoking.value.id]).url,
        {},
        { preserveScroll: true, onSuccess: () => (revoking.value = null) },
    );
}
const approved = computed(
    () => props.devices.filter((d) => d.status === 'approved').length,
);
</script>

<template>
    <Head :title="store.name" />

    <div class="mx-auto flex w-full max-w-6xl flex-col gap-6 p-4 md:p-6">
        <header>
            <p class="text-sm text-muted-foreground">
                {{ t('Store') }}
                <template v-if="store.account">
                    ·
                    <Link
                        :href="showAccount(store.account.id)"
                        class="hover:underline"
                        >{{ store.account.name }}</Link
                    >
                </template>
            </p>
            <h1
                class="flex flex-wrap items-center gap-3 text-2xl font-extrabold tracking-tight"
            >
                {{ store.name }}
                <span class="font-mono text-base text-muted-foreground">{{
                    store.login_code
                }}</span>
                <span
                    v-if="licence"
                    class="rounded-full px-2.5 py-0.5 text-xs font-semibold"
                    :class="
                        licenceBadge(licence.days_left, licence.status).tone
                    "
                    >{{
                        t(
                            licenceBadge(licence.days_left, licence.status)
                                .label,
                            licenceBadge(licence.days_left, licence.status)
                                .values,
                        )
                    }}</span
                >
            </h1>
            <p class="text-sm text-muted-foreground">
                {{
                    t(':bills bills in 30 days · :staff staff', {
                        bills: usage.bills_30d.toLocaleString('en-IN'),
                        staff: usage.staff,
                    })
                }}
                ·
                {{
                    usage.last_bill_at
                        ? t('last bill :when', {
                              when: formatDateTime(usage.last_bill_at, locale),
                          })
                        : t('no bills yet')
                }}
            </p>
        </header>

        <div class="grid gap-6 lg:grid-cols-[3fr_2fr]">
            <section
                class="flex flex-col gap-4 rounded-xl border bg-card p-5 shadow-xs"
            >
                <h2 class="font-bold">{{ t('Store details') }}</h2>
                <StoreFieldsForm
                    :model-value="details"
                    :errors="detailErrors"
                    :prefix-locked="store.prefix_locked"
                    :suggest="false"
                />
                <label class="flex items-center gap-2 text-sm">
                    <input
                        v-model="details.is_active"
                        type="checkbox"
                        class="size-4 accent-primary"
                    />
                    {{ t('Store is switched on (staff can log in)') }}
                </label>
                <Button
                    class="self-end"
                    :disabled="details.processing || !details.isDirty"
                    data-test="save-store-details"
                    @click="saveDetails"
                    >{{ t('Save') }}</Button
                >
            </section>

            <section class="flex flex-col gap-6">
                <div
                    v-if="licence"
                    class="flex flex-col gap-3 rounded-xl border bg-card p-5 shadow-xs"
                >
                    <h2 class="flex items-center gap-2 font-bold">
                        <CalendarPlus class="size-4 text-primary" />{{
                            t('Renew licence')
                        }}
                    </h2>
                    <p class="text-sm text-muted-foreground">
                        {{
                            t(
                                'Expires :date. Renewing adds to that date, or to today if it has already expired.',
                                {
                                    date: formatDate(
                                        licence.expires_on,
                                        locale,
                                    ),
                                },
                            )
                        }}
                    </p>
                    <div class="flex flex-wrap gap-2">
                        <select
                            v-model.number="renewForm.months"
                            class="h-9 rounded-md border border-input bg-card px-3 text-sm"
                            data-test="renew-months"
                        >
                            <option v-for="m in months" :key="m" :value="m">
                                {{
                                    m === 1
                                        ? t('1 month')
                                        : t(':count months', { count: m })
                                }}
                            </option>
                        </select>
                        <Input
                            v-model="renewForm.note"
                            class="min-w-40 flex-1"
                            :placeholder="t('Note, e.g. paid by UPI')"
                        />
                    </div>
                    <Button
                        class="self-end"
                        :disabled="renewForm.processing"
                        data-test="renew"
                        @click="doRenew"
                        >{{ t('Renew') }}</Button
                    >
                </div>

                <div
                    v-if="licence"
                    class="flex flex-col gap-3 rounded-xl border bg-card p-5 shadow-xs"
                >
                    <h2 class="font-bold">{{ t('Licence settings') }}</h2>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <div class="grid gap-1.5">
                            <Label for="lic-plan">{{ t('Plan') }}</Label>
                            <select
                                id="lic-plan"
                                v-model="licenceForm.plan"
                                class="h-9 rounded-md border border-input bg-card px-3 text-sm capitalize"
                            >
                                <option v-for="p in plans" :key="p" :value="p">
                                    {{ t(p) }}
                                </option>
                            </select>
                        </div>
                        <div class="grid gap-1.5">
                            <Label for="lic-devices">{{
                                t('Billing counters allowed')
                            }}</Label>
                            <Input
                                id="lic-devices"
                                v-model.number="licenceForm.max_devices"
                                type="number"
                                min="1"
                                max="50"
                                data-test="licence-max-devices"
                            />
                            <InputError
                                :message="licenceForm.errors.max_devices"
                            />
                        </div>
                        <div class="grid gap-1.5">
                            <Label for="lic-expiry">{{
                                t('Expires on')
                            }}</Label>
                            <Input
                                id="lic-expiry"
                                v-model="licenceForm.expires_on"
                                type="date"
                            />
                            <InputError
                                :message="licenceForm.errors.expires_on"
                            />
                        </div>
                        <div class="grid gap-1.5">
                            <Label for="lic-status">{{ t('Status') }}</Label>
                            <select
                                id="lic-status"
                                v-model="licenceForm.status"
                                class="h-9 rounded-md border border-input bg-card px-3 text-sm"
                                data-test="licence-status"
                            >
                                <option value="active">
                                    {{ t('Active') }}
                                </option>
                                <option value="suspended">
                                    {{ t('Suspended') }}
                                </option>
                            </select>
                        </div>
                        <div class="grid gap-1.5 sm:col-span-2">
                            <Label for="lic-note">{{
                                t('Note (for the history)')
                            }}</Label>
                            <Input id="lic-note" v-model="licenceForm.note" />
                        </div>
                    </div>
                    <Button
                        class="self-end"
                        :disabled="
                            licenceForm.processing || !licenceForm.isDirty
                        "
                        data-test="save-licence"
                        @click="saveLicence"
                        >{{ t('Save licence') }}</Button
                    >
                </div>

                <div class="rounded-xl border bg-card shadow-xs">
                    <h2
                        class="flex items-center gap-2 border-b px-4 py-3 font-bold"
                    >
                        <MonitorSmartphone class="size-4 text-primary" />{{
                            t('Billing counters')
                        }}
                        <span
                            class="ml-auto text-sm font-normal text-muted-foreground"
                            >{{
                                t(':used of :max', {
                                    used: approved,
                                    max: licence?.max_devices ?? 0,
                                })
                            }}</span
                        >
                    </h2>
                    <ul v-if="devices.length" class="divide-y text-sm">
                        <li
                            v-for="d in devices"
                            :key="d.id"
                            class="flex items-center gap-3 px-4 py-2.5"
                        >
                            <span
                                class="flex size-7 items-center justify-center rounded-md bg-secondary font-mono text-xs font-bold"
                                >{{ d.counter_code ?? '?' }}</span
                            >
                            <span class="grid flex-1">
                                <span class="font-semibold"
                                    >{{ d.name
                                    }}<span
                                        v-if="d.status === 'pending'"
                                        class="ml-2 text-xs font-normal text-saffron"
                                        >{{ t('waiting for approval') }}</span
                                    ></span
                                >
                                <span class="text-xs text-muted-foreground">{{
                                    d.last_seen_at
                                        ? t('Last seen :when', {
                                              when: formatDateTime(
                                                  d.last_seen_at,
                                                  locale,
                                              ),
                                          })
                                        : t('Not used yet')
                                }}</span>
                            </span>
                            <Button
                                size="icon"
                                variant="ghost"
                                class="size-8 text-muted-foreground"
                                :aria-label="t('Remove counter')"
                                data-test="revoke-device"
                                @click="revoking = d"
                                ><X class="size-4"
                            /></Button>
                        </li>
                    </ul>
                    <p v-else class="px-4 py-4 text-sm text-muted-foreground">
                        {{
                            t(
                                'No counters yet. The store manager registers them from Counters.',
                            )
                        }}
                    </p>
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

    <Dialog
        :open="revoking !== null"
        @update:open="(v) => !v && (revoking = null)"
    >
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{
                    t('Remove :name?', { name: revoking?.name ?? '' })
                }}</DialogTitle>
                <DialogDescription>{{
                    t(
                        'This browser can no longer bill or log in with a passcode. Its counter letter is not reused.',
                    )
                }}</DialogDescription>
            </DialogHeader>
            <DialogFooter>
                <Button variant="outline" @click="revoking = null">{{
                    t('Back')
                }}</Button>
                <Button
                    variant="destructive"
                    data-test="confirm-revoke"
                    @click="doRevoke"
                    >{{ t('Remove counter') }}</Button
                >
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
