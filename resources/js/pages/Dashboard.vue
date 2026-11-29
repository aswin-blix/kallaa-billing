<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3';
import {
    CalendarClock,
    CircleCheck,
    CircleDashed,
    KeyRound,
    LoaderCircle,
    MonitorSmartphone,
    Store,
} from '@lucide/vue';
import { computed } from 'vue';
import { useTrans } from '@/composables/useTrans';
import { dashboard } from '@/routes';
import { switchMethod } from '@/routes/stores';

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Dashboard', href: dashboard() }],
    },
});

const page = usePage();
const { t, locale } = useTrans();

const user = computed(() => page.props.auth.user);
const tenant = computed(() => page.props.tenant);
const store = computed(() => tenant.value?.currentStore ?? null);
const licence = computed(() => tenant.value?.licence ?? null);
const isOwner = computed(() => user.value?.role === 'owner');

const greeting = computed(() => {
    const hour = new Date().getHours();

    return hour < 12
        ? 'Good morning'
        : hour < 17
          ? 'Good afternoon'
          : 'Good evening';
});

const expiresOn = computed(() =>
    licence.value
        ? new Intl.DateTimeFormat(locale.value === 'ta' ? 'ta-IN' : 'en-IN', {
              day: 'numeric',
              month: 'long',
              year: 'numeric',
          }).format(new Date(licence.value.expiresOn))
        : '',
);

const licenceTone = computed(() => {
    const days = licence.value?.daysLeft ?? -1;

    if (days < 0 || licence.value?.status !== 'active') return 'bad';
    if (days <= 7) return 'warn';

    return 'ok';
});

function localName(s: { name: string; name_ta: string | null }): string {
    return locale.value === 'ta' && s.name_ta ? s.name_ta : s.name;
}

type Step = {
    title: string;
    detail?: string;
    state: 'done' | 'next' | 'planned';
};

const steps: Step[] = [
    {
        title: 'Stores and logins, kept separate',
        detail: 'Each store sees only its own data.',
        state: 'done',
    },
    {
        title: 'Staff logins, passcodes and counters',
        detail: 'Add staff and approve counters from the Store menu.',
        state: 'done',
    },
    {
        title: 'Products, units and price lists',
        detail: 'Add products one by one, or upload your Excel list.',
        state: 'done',
    },
    { title: 'Purchases and stock', state: 'next' },
    { title: 'Billing counter', state: 'planned' },
    { title: 'Reports', state: 'planned' },
];
</script>

<template>
    <Head :title="t('Dashboard')" />

    <div class="mx-auto flex w-full max-w-6xl flex-col gap-6 p-4 md:p-6">
        <section class="flex flex-col gap-1">
            <p class="text-sm font-semibold text-saffron">
                {{ t(greeting) }}, {{ user?.name }}
            </p>
            <h1
                class="text-2xl font-extrabold tracking-tight text-balance md:text-3xl"
            >
                <template v-if="store">{{ localName(store) }}</template>
                <template v-else>Kallaa Billing</template>
            </h1>
            <p v-if="tenant?.account" class="text-sm text-muted-foreground">
                {{ tenant.account.name }}
                <template v-if="isOwner && tenant.stores.length > 1">
                    ·
                    {{
                        t('Owner view across :count stores', {
                            count: tenant.stores.length,
                        })
                    }}
                </template>
            </p>
        </section>

        <section v-if="store" class="grid gap-4 md:grid-cols-3">
            <article
                class="flex flex-col gap-3 rounded-xl border bg-card p-5 shadow-xs"
            >
                <div
                    class="flex items-center gap-2 text-sm font-semibold text-muted-foreground"
                >
                    <Store class="size-4 text-primary" />
                    {{ t('You are working in') }}
                </div>
                <div>
                    <p class="text-lg font-bold">{{ store.name }}</p>
                    <p
                        v-if="store.name_ta"
                        class="text-sm text-muted-foreground"
                        lang="ta"
                    >
                        {{ store.name_ta }}
                    </p>
                    <p v-if="store.city" class="text-sm text-muted-foreground">
                        {{ store.city }}
                    </p>
                </div>
            </article>

            <article
                class="flex flex-col gap-3 rounded-xl border bg-card p-5 shadow-xs"
            >
                <div
                    class="flex items-center gap-2 text-sm font-semibold text-muted-foreground"
                >
                    <KeyRound class="size-4 text-primary" />
                    {{ t('Store login code') }}
                </div>
                <p
                    class="font-mono text-3xl font-semibold tracking-[0.2em]"
                    data-test="store-login-code"
                >
                    {{ store.login_code }}
                </p>
                <p class="text-sm text-muted-foreground">
                    {{
                        t(
                            'Staff enter this code with their username to log in.',
                        )
                    }}
                </p>
            </article>

            <article
                v-if="licence"
                class="flex flex-col gap-3 rounded-xl border p-5 shadow-xs"
                :class="{
                    'border-emerald-600/30 bg-emerald-50 dark:bg-emerald-950/30':
                        licenceTone === 'ok',
                    'border-amber-500/40 bg-amber-50 dark:bg-amber-950/30':
                        licenceTone === 'warn',
                    'border-red-500/40 bg-red-50 dark:bg-red-950/30':
                        licenceTone === 'bad',
                }"
            >
                <div
                    class="flex items-center gap-2 text-sm font-semibold text-muted-foreground"
                >
                    <CalendarClock class="size-4 text-primary" />
                    {{ t('Licence') }}
                </div>
                <p class="text-3xl font-extrabold tabular-nums">
                    {{
                        t(':days days left', {
                            days: Math.max(licence.daysLeft, 0),
                        })
                    }}
                </p>
                <div class="flex flex-col gap-1 text-sm text-muted-foreground">
                    <span>{{
                        t('Expires on :date', { date: expiresOn })
                    }}</span>
                    <span class="flex items-center gap-1.5">
                        <MonitorSmartphone class="size-3.5" />
                        {{
                            t('Up to :count billing counters', {
                                count: licence.maxDevices,
                            })
                        }}
                    </span>
                </div>
            </article>
        </section>

        <section
            v-if="isOwner && tenant && tenant.stores.length > 1"
            class="flex flex-col gap-3"
        >
            <h2
                class="text-sm font-bold tracking-wide text-muted-foreground uppercase"
            >
                {{ t('All your stores') }}
            </h2>
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                <button
                    v-for="s in tenant.stores"
                    :key="s.id"
                    type="button"
                    class="flex items-center gap-3 rounded-xl border bg-card p-4 text-left shadow-xs transition hover:border-primary/50 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    :class="
                        s.id === store?.id
                            ? 'border-primary ring-1 ring-primary/30'
                            : ''
                    "
                    @click="
                        s.id !== store?.id && router.post(switchMethod(s.id))
                    "
                >
                    <span
                        class="flex size-10 items-center justify-center rounded-lg bg-secondary text-primary"
                    >
                        <Store class="size-5" />
                    </span>
                    <span class="grid min-w-0 flex-1">
                        <span class="leading-snug font-semibold break-words">{{
                            localName(s)
                        }}</span>
                        <span class="text-xs text-muted-foreground"
                            >{{ s.login_code }} · {{ s.city }}</span
                        >
                    </span>
                    <span
                        v-if="s.id === store?.id"
                        class="shrink-0 rounded-full bg-primary px-2 py-0.5 text-xs font-semibold text-primary-foreground"
                    >
                        {{ t('Current') }}
                    </span>
                    <span v-else class="text-xs font-semibold text-primary">{{
                        t('Open')
                    }}</span>
                </button>
            </div>
        </section>

        <section class="rounded-xl border bg-card p-5 shadow-xs">
            <h2 class="mb-4 text-lg font-bold">
                {{ t('Getting your shop ready') }}
            </h2>
            <ol class="flex flex-col divide-y">
                <li
                    v-for="step in steps"
                    :key="step.title"
                    class="flex items-start gap-3 py-3"
                >
                    <CircleCheck
                        v-if="step.state === 'done'"
                        class="mt-0.5 size-5 shrink-0 text-primary"
                    />
                    <LoaderCircle
                        v-else-if="step.state === 'next'"
                        class="mt-0.5 size-5 shrink-0 text-saffron"
                    />
                    <CircleDashed
                        v-else
                        class="mt-0.5 size-5 shrink-0 text-muted-foreground/60"
                    />
                    <div class="flex-1">
                        <p
                            class="font-semibold"
                            :class="
                                step.state === 'planned'
                                    ? 'text-muted-foreground'
                                    : ''
                            "
                        >
                            {{ t(step.title) }}
                        </p>
                        <p
                            v-if="step.detail"
                            class="text-sm text-muted-foreground"
                        >
                            {{ t(step.detail) }}
                        </p>
                    </div>
                    <span
                        class="rounded-full px-2 py-0.5 text-xs font-semibold"
                        :class="{
                            'bg-primary/10 text-primary': step.state === 'done',
                            'bg-saffron/15 text-saffron': step.state === 'next',
                            'bg-muted text-muted-foreground':
                                step.state === 'planned',
                        }"
                    >
                        {{
                            t(
                                step.state === 'done'
                                    ? 'Ready'
                                    : step.state === 'next'
                                      ? 'Building next'
                                      : 'Planned',
                            )
                        }}
                    </span>
                </li>
            </ol>
        </section>
    </div>
</template>
