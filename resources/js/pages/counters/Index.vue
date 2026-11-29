<script setup lang="ts">
import { Form, Head, router } from '@inertiajs/vue3';
import {
    Check,
    Clock,
    Laptop,
    MonitorSmartphone,
    Pencil,
    X,
} from '@lucide/vue';
import { computed, ref } from 'vue';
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
import {
    approve,
    destroy,
    index,
    registerThisBrowser,
    rename,
} from '@/routes/counters';

type Device = {
    id: string;
    name: string;
    status: 'pending' | 'approved' | 'revoked';
    code: string | null;
    lastSeenAt: string | null;
    requestedAt: string | null;
    userAgent: string | null;
    isThisBrowser: boolean;
};

const props = defineProps<{
    devices: Device[];
    maxDevices: number;
    approvedCount: number;
    thisBrowserRegistered: boolean;
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Counters', href: index() }] },
});

const { t, locale } = useTrans();

const pending = computed(() =>
    props.devices.filter((d) => d.status === 'pending'),
);
const approved = computed(() =>
    props.devices.filter((d) => d.status === 'approved'),
);
const removed = computed(() =>
    props.devices.filter((d) => d.status === 'revoked'),
);
const full = computed(() => props.approvedCount >= props.maxDevices);

const errorMessage = ref<string | undefined>();
const confirming = ref<Device | null>(null);
const renaming = ref<Device | null>(null);

function when(iso: string | null): string {
    if (!iso) return t('Never');

    return new Intl.DateTimeFormat(locale.value === 'ta' ? 'ta-IN' : 'en-IN', {
        day: 'numeric',
        month: 'short',
        hour: 'numeric',
        minute: '2-digit',
    }).format(new Date(iso));
}

function browserName(agent: string | null): string {
    if (!agent) return '';
    const browser = /Edg\//.test(agent)
        ? 'Edge'
        : /Chrome\//.test(agent)
          ? 'Chrome'
          : /Firefox\//.test(agent)
            ? 'Firefox'
            : /Safari\//.test(agent)
              ? 'Safari'
              : '';
    const os = /Android/.test(agent)
        ? 'Android'
        : /Windows/.test(agent)
          ? 'Windows'
          : /iPhone|iPad/.test(agent)
            ? 'iOS'
            : /Mac OS/.test(agent)
              ? 'Mac'
              : /Linux/.test(agent)
                ? 'Linux'
                : '';

    return [browser, os].filter(Boolean).join(' · ');
}

function approveDevice(device: Device): void {
    errorMessage.value = undefined;
    router.post(
        approve(device.id),
        {},
        {
            preserveScroll: true,
            onError: (e) => (errorMessage.value = e.device),
        },
    );
}

function remove(device: Device): void {
    router.delete(destroy(device.id), {
        preserveScroll: true,
        onFinish: () => (confirming.value = null),
    });
}
</script>

<template>
    <Head :title="t('Counters')" />

    <div class="mx-auto flex w-full max-w-4xl flex-col gap-6 p-4 md:p-6">
        <header class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="text-2xl font-extrabold tracking-tight">
                    {{ t('Counters') }}
                </h1>
                <p class="text-sm text-muted-foreground">
                    {{
                        t('Browsers and tablets that can bill for this store.')
                    }}
                </p>
            </div>
            <div class="min-w-48">
                <div class="mb-1 flex justify-between text-sm">
                    <span class="font-semibold">{{
                        t(':used of :max counters in use', {
                            used: approvedCount,
                            max: maxDevices,
                        })
                    }}</span>
                </div>
                <div
                    class="h-2 overflow-hidden rounded-full bg-muted"
                    role="progressbar"
                    :aria-valuenow="approvedCount"
                    :aria-valuemax="maxDevices"
                >
                    <div
                        class="h-full rounded-full"
                        :class="full ? 'bg-saffron' : 'bg-primary'"
                        :style="{
                            width: `${maxDevices ? Math.min(100, (approvedCount / maxDevices) * 100) : 0}%`,
                        }"
                    />
                </div>
            </div>
        </header>

        <p
            v-if="errorMessage"
            class="rounded-lg border border-destructive/40 bg-destructive/10 p-3 text-sm text-destructive"
            role="alert"
        >
            {{ errorMessage }}
        </p>

        <section v-if="pending.length" class="flex flex-col gap-3">
            <h2
                class="flex items-center gap-2 text-sm font-bold tracking-wide text-saffron uppercase"
            >
                <Clock class="size-4" />{{ t('Waiting for your approval') }}
            </h2>
            <article
                v-for="device in pending"
                :key="device.id"
                class="flex flex-wrap items-center gap-4 rounded-xl border border-saffron/40 bg-saffron/5 p-4"
            >
                <MonitorSmartphone class="size-6 text-saffron" />
                <div class="min-w-0 flex-1">
                    <p class="font-semibold">{{ device.name }}</p>
                    <p class="text-sm text-muted-foreground">
                        {{ browserName(device.userAgent) }} ·
                        {{
                            t('Asked :when', { when: when(device.requestedAt) })
                        }}
                    </p>
                </div>
                <div class="flex gap-2">
                    <Button size="sm" variant="outline" @click="remove(device)"
                        ><X class="size-4" />{{ t('Decline') }}</Button
                    >
                    <Button
                        size="sm"
                        :disabled="full"
                        @click="approveDevice(device)"
                        ><Check class="size-4" />{{ t('Approve') }}</Button
                    >
                </div>
            </article>
            <p v-if="full" class="text-sm text-muted-foreground">
                {{
                    t(
                        'All counters on this licence are in use. Remove one below before approving another.',
                    )
                }}
            </p>
        </section>

        <section class="flex flex-col gap-3">
            <h2
                class="text-sm font-bold tracking-wide text-muted-foreground uppercase"
            >
                {{ t('Approved counters') }}
            </h2>
            <div
                v-if="approved.length === 0"
                class="rounded-xl border border-dashed p-6 text-center text-sm text-muted-foreground"
            >
                {{
                    t(
                        'No counters yet. Register this browser below, or open Kallaa on the billing computer and ask to become a counter.',
                    )
                }}
            </div>
            <article
                v-for="device in approved"
                :key="device.id"
                class="flex flex-wrap items-center gap-4 rounded-xl border bg-card p-4 shadow-xs"
            >
                <span
                    class="flex size-11 items-center justify-center rounded-lg bg-primary font-mono text-lg font-bold text-primary-foreground"
                    >{{ device.code }}</span
                >
                <div class="min-w-0 flex-1">
                    <p class="flex items-center gap-2 font-semibold">
                        {{ device.name }}
                        <span
                            v-if="device.isThisBrowser"
                            class="rounded-full bg-primary/10 px-2 py-0.5 text-xs text-primary"
                            >{{ t('This browser') }}</span
                        >
                    </p>
                    <p class="text-sm text-muted-foreground">
                        {{ browserName(device.userAgent) }} ·
                        {{
                            t('Last used :when', {
                                when: when(device.lastSeenAt),
                            })
                        }}
                    </p>
                </div>
                <div class="flex gap-2">
                    <Button
                        size="sm"
                        variant="ghost"
                        :aria-label="t('Rename')"
                        @click="renaming = device"
                        ><Pencil class="size-4"
                    /></Button>
                    <Button
                        size="sm"
                        variant="outline"
                        @click="confirming = device"
                        >{{ t('Remove') }}</Button
                    >
                </div>
            </article>
        </section>

        <section
            v-if="!thisBrowserRegistered"
            class="flex flex-col gap-3 rounded-xl border bg-card p-5 shadow-xs"
        >
            <h2 class="flex items-center gap-2 font-bold">
                <Laptop class="size-5 text-primary" />{{
                    t('Use this browser as a counter')
                }}
            </h2>
            <p class="text-sm text-muted-foreground">
                {{
                    t(
                        'Do this on the computer or tablet at the billing desk. It is approved straight away.',
                    )
                }}
            </p>
            <Form
                v-bind="registerThisBrowser.form()"
                v-slot="{ errors, processing }"
                class="flex flex-wrap items-start gap-3"
            >
                <div class="grid min-w-56 flex-1 gap-1">
                    <Label for="counter-name" class="sr-only">{{
                        t('Counter name')
                    }}</Label>
                    <Input
                        id="counter-name"
                        name="name"
                        required
                        :placeholder="t('Front desk')"
                    />
                    <InputError :message="errors.name || errors.device" />
                </div>
                <Button type="submit" :disabled="processing || full">{{
                    t('Register this browser')
                }}</Button>
            </Form>
        </section>

        <details v-if="removed.length" class="rounded-xl border p-4 text-sm">
            <summary class="cursor-pointer font-semibold text-muted-foreground">
                {{ t('Removed counters (:count)', { count: removed.length }) }}
            </summary>
            <ul class="mt-3 flex flex-col gap-2">
                <li
                    v-for="device in removed"
                    :key="device.id"
                    class="flex justify-between text-muted-foreground"
                >
                    <span>{{ device.code }} · {{ device.name }}</span>
                    <span>{{
                        t('Code :code is not reused', {
                            code: device.code ?? '-',
                        })
                    }}</span>
                </li>
            </ul>
        </details>
    </div>

    <Dialog
        :open="!!confirming"
        @update:open="(open) => !open && (confirming = null)"
    >
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{
                    t('Remove :name?', { name: confirming?.name ?? '' })
                }}</DialogTitle>
                <DialogDescription>{{
                    t(
                        'It will stop billing straight away and anyone logged in there is signed out. Its code is never reused, so past bills stay unique.',
                    )
                }}</DialogDescription>
            </DialogHeader>
            <DialogFooter>
                <Button variant="outline" @click="confirming = null">{{
                    t('Keep it')
                }}</Button>
                <Button
                    variant="destructive"
                    @click="confirming && remove(confirming)"
                    >{{ t('Remove counter') }}</Button
                >
            </DialogFooter>
        </DialogContent>
    </Dialog>

    <Dialog
        :open="!!renaming"
        @update:open="(open) => !open && (renaming = null)"
    >
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{ t('Rename counter') }}</DialogTitle>
            </DialogHeader>
            <Form
                v-if="renaming"
                v-bind="rename.form(renaming.id)"
                v-slot="{ errors, processing }"
                class="flex flex-col gap-4"
                @success="renaming = null"
            >
                <div class="grid gap-2">
                    <Label for="rename-input">{{ t('Counter name') }}</Label>
                    <Input
                        id="rename-input"
                        name="name"
                        :default-value="renaming.name"
                        required
                    />
                    <InputError :message="errors.name" />
                </div>
                <DialogFooter>
                    <Button type="submit" :disabled="processing">{{
                        t('Save')
                    }}</Button>
                </DialogFooter>
            </Form>
        </DialogContent>
    </Dialog>
</template>
