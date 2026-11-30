<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { AlertTriangle, CheckCircle2, CloudOff } from '@lucide/vue';
import { ref } from 'vue';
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
import { formatDateTime, formatMoney } from '@/lib/format';
import { accept, checked, discard } from '@/routes/billing/review';
import { review } from '@/routes/billing';
import { show as showSale } from '@/routes/sales';

type Held = {
    id: string;
    number: string | null;
    grand_total: string | null;
    error: string;
    attempts: number;
    by: string | null;
    sold_at: string | null;
    items: number;
    created_at: string;
};
type Flagged = {
    id: string;
    number: string;
    printed_number: string | null;
    sold_at: string;
    grand_total: string;
    status: string;
    by: string | null;
    issues: { code: string; message: string }[];
};

defineProps<{
    failures: Held[];
    failuresTotal: number;
    flagged: Flagged[];
    flaggedTotal: number;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Offline bills to check', href: review() }],
    },
});

const { t, locale } = useTrans();
const money = (v: string | null) =>
    v === null ? '—' : formatMoney(v, locale.value);

const accepting = ref<Held | null>(null);
const acceptError = ref<string | undefined>();
const busy = ref(false);
function doAccept(): void {
    if (!accepting.value) return;
    busy.value = true;
    router.post(
        accept(accepting.value.id).url,
        {},
        {
            preserveScroll: true,
            onSuccess: () => (accepting.value = null),
            onError: (e) => (acceptError.value = e.failure),
            onFinish: () => (busy.value = false),
        },
    );
}

const discarding = ref<Held | null>(null);
const discardForm = useForm({ note: '' });
function doDiscard(): void {
    if (!discarding.value) return;
    discardForm.post(discard(discarding.value.id).url, {
        preserveScroll: true,
        onSuccess: () => {
            discarding.value = null;
            discardForm.reset();
        },
    });
}

function markChecked(s: Flagged): void {
    router.post(checked(s.id).url, {}, { preserveScroll: true });
}
</script>

<template>
    <Head :title="t('Offline bills to check')" />

    <div class="mx-auto flex w-full max-w-5xl flex-col gap-6 p-4 md:p-6">
        <header>
            <h1
                class="flex items-center gap-2 text-2xl font-extrabold tracking-tight"
            >
                <CloudOff class="size-6 text-primary" />{{
                    t('Offline bills to check')
                }}
            </h1>
            <p class="text-sm text-muted-foreground">
                {{
                    t(
                        'Bills made while a counter had no internet. Most are saved straight away; these need a look.',
                    )
                }}
            </p>
        </header>

        <section class="flex flex-col gap-3">
            <h2 class="flex items-center gap-2 font-bold">
                <AlertTriangle class="size-4 text-saffron" />{{
                    t('Held back')
                }}
                <span class="text-sm font-normal text-muted-foreground">{{
                    t('not saved yet: accept or discard')
                }}</span>
            </h2>
            <div
                v-for="f in failures"
                :key="f.id"
                class="flex flex-wrap items-center gap-3 rounded-xl border bg-card p-4 shadow-xs"
            >
                <div class="grid min-w-0 flex-1 gap-0.5">
                    <p class="font-semibold">
                        <span class="font-mono">{{
                            f.number ?? t('No number')
                        }}</span>
                        · {{ money(f.grand_total) }}
                    </p>
                    <p class="text-sm text-destructive">{{ f.error }}</p>
                    <p class="text-xs text-muted-foreground">
                        {{
                            f.items === 1
                                ? t('1 item')
                                : t(':count items', { count: f.items })
                        }}
                        <template v-if="f.by"> · {{ f.by }}</template>
                        <template v-if="f.sold_at">
                            · {{ t('billed') }}
                            {{ formatDateTime(f.sold_at, locale) }}</template
                        >
                        <template v-if="f.attempts > 1">
                            ·
                            {{
                                t('sent :count times', { count: f.attempts })
                            }}</template
                        >
                    </p>
                </div>
                <div class="flex gap-2">
                    <Button
                        variant="outline"
                        size="sm"
                        data-test="discard-held"
                        @click="discarding = f"
                        >{{ t('Discard') }}</Button
                    >
                    <Button
                        size="sm"
                        data-test="accept-held"
                        @click="
                            acceptError = undefined;
                            accepting = f;
                        "
                        >{{ t('Accept bill') }}</Button
                    >
                </div>
            </div>
            <p
                v-if="failuresTotal > failures.length"
                class="text-sm text-muted-foreground"
            >
                {{
                    t(
                        'Showing the oldest :shown of :total. The rest appear as you deal with these.',
                        { shown: failures.length, total: failuresTotal },
                    )
                }}
            </p>
            <p
                v-if="!failures.length"
                class="flex items-center gap-2 rounded-xl border bg-card px-4 py-4 text-sm text-muted-foreground"
            >
                <CheckCircle2 class="size-4 text-primary" />{{
                    t('Nothing held back.')
                }}
            </p>
        </section>

        <section class="flex flex-col gap-3">
            <h2 class="font-bold">
                {{ t('Saved with something to check') }}
            </h2>
            <div
                v-for="s in flagged"
                :key="s.id"
                class="flex flex-wrap items-start gap-3 rounded-xl border bg-card p-4 shadow-xs"
            >
                <div class="grid min-w-0 flex-1 gap-1">
                    <p class="font-semibold">
                        <Link
                            :href="showSale(s.id)"
                            class="font-mono hover:underline"
                            >{{ s.number }}</Link
                        >
                        <span
                            v-if="s.printed_number"
                            class="ml-2 text-xs text-muted-foreground"
                            >({{
                                t('printed as :number', {
                                    number: s.printed_number,
                                })
                            }})</span
                        >
                        · {{ money(s.grand_total) }}
                    </p>
                    <ul class="list-disc pl-5 text-sm">
                        <li v-for="(i, n) in s.issues" :key="n">
                            {{ i.message }}
                        </li>
                    </ul>
                    <p class="text-xs text-muted-foreground">
                        {{ formatDateTime(s.sold_at, locale)
                        }}<template v-if="s.by"> · {{ s.by }}</template>
                    </p>
                </div>
                <Button
                    size="sm"
                    variant="outline"
                    data-test="mark-checked"
                    @click="markChecked(s)"
                >
                    <CheckCircle2 class="size-4" />{{ t('Checked') }}
                </Button>
            </div>
            <p
                v-if="flaggedTotal > flagged.length"
                class="text-sm text-muted-foreground"
            >
                {{
                    t(
                        'Showing the oldest :shown of :total. The rest appear as you deal with these.',
                        { shown: flagged.length, total: flaggedTotal },
                    )
                }}
            </p>
            <p
                v-if="!flagged.length"
                class="flex items-center gap-2 rounded-xl border bg-card px-4 py-4 text-sm text-muted-foreground"
            >
                <CheckCircle2 class="size-4 text-primary" />{{
                    t('Nothing to check.')
                }}
            </p>
        </section>
    </div>

    <Dialog
        :open="accepting !== null"
        @update:open="(v) => !v && (accepting = null)"
    >
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{
                    t('Accept :number?', { number: accepting?.number ?? '' })
                }}</DialogTitle>
                <DialogDescription>
                    {{
                        t(
                            "It is saved exactly as the counter made it (prices and discounts included), stock and payments are recorded, and it stays the cashier's bill.",
                        )
                    }}
                </DialogDescription>
            </DialogHeader>
            <InputError :message="acceptError" />
            <DialogFooter>
                <Button variant="outline" @click="accepting = null">{{
                    t('Back')
                }}</Button>
                <Button
                    :disabled="busy"
                    data-test="confirm-accept"
                    @click="doAccept"
                    >{{ t('Accept bill') }}</Button
                >
            </DialogFooter>
        </DialogContent>
    </Dialog>

    <Dialog
        :open="discarding !== null"
        @update:open="(v) => !v && (discarding = null)"
    >
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{
                    t('Discard :number?', { number: discarding?.number ?? '' })
                }}</DialogTitle>
                <DialogDescription>{{
                    t(
                        'It will not become a bill. Use this for test bills or bills entered again by hand.',
                    )
                }}</DialogDescription>
            </DialogHeader>
            <div class="grid gap-1.5">
                <Label for="discard-note">{{ t('Why?') }}</Label>
                <Input
                    id="discard-note"
                    v-model="discardForm.note"
                    data-test="discard-note"
                />
                <InputError :message="discardForm.errors.note" />
            </div>
            <DialogFooter>
                <Button variant="outline" @click="discarding = null">{{
                    t('Back')
                }}</Button>
                <Button
                    variant="destructive"
                    :disabled="discardForm.processing"
                    data-test="confirm-discard"
                    @click="doDiscard"
                    >{{ t('Discard') }}</Button
                >
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
