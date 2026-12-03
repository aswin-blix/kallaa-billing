<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import {
    CalendarClock,
    History,
    PencilLine,
    Search,
    Trash2,
} from '@lucide/vue';
import { ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import Pagination from '@/components/Pagination.vue';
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
import { formatDate, formatMoney, formatQuantity } from '@/lib/format';
import { expiry, movements } from '@/routes/stock';
import { create as newAdjustment } from '@/routes/stock/adjustments';
import { update as updateBatch } from '@/routes/stock/batches';

type Show = 'all' | 'expired' | '30' | '60' | '90';
type Row = {
    id: string;
    product_id: string;
    code: string;
    name: string;
    name_ta: string | null;
    unit: string | null;
    decimals: number;
    batch_no: string;
    expiry_date: string | null;
    days_left: number | null;
    mrp: string | null;
    qty: string;
    value: string;
    corrected_at: string | null;
};
type Bucket = { count: number; value: string };

const props = defineProps<{
    rows: {
        data: Row[];
        total: number;
        last_page: number;
        links: { url: string | null; label: string; active: boolean }[];
    };
    filters: { show: Show; search: string };
    summary: { expired: Bucket; within30: Bucket; within90: Bucket };
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Expiry', href: expiry() }] },
});

const { t, locale } = useTrans();
const search = ref(props.filters.search);
const show = ref<Show>(props.filters.show);

let timer: ReturnType<typeof setTimeout> | undefined;
watch(search, () => {
    clearTimeout(timer);
    timer = setTimeout(reload, 300);
});
watch(show, reload);

function reload(): void {
    router.get(
        expiry(),
        {
            search: search.value || undefined,
            show: show.value === 'all' ? undefined : show.value,
        },
        { preserveState: true, preserveScroll: true, replace: true },
    );
}

const toggle = (value: Show) =>
    (show.value = show.value === value ? 'all' : value);

/** How near the expiry is, in words and colour. A batch is good through its expiry date. */
function state(row: Row): { label: string; class: string } {
    const days = row.days_left ?? 0;
    if (days < 0)
        return {
            label: t('Expired :days days ago', { days: -days }),
            class: 'bg-destructive/10 text-destructive',
        };
    if (days === 0)
        return {
            label: t('Expires today'),
            class: 'bg-destructive/10 text-destructive',
        };
    return {
        label: t(':days days left', { days }),
        class:
            days <= 30
                ? 'bg-saffron/15 text-saffron'
                : days <= 90
                  ? 'bg-muted text-foreground'
                  : 'bg-primary/10 text-primary',
    };
}

const name = (r: Row) =>
    locale.value === 'ta' && r.name_ta ? r.name_ta : r.name;
const money = (v: string | number) => formatMoney(v, locale.value);

// Correct a batch's expiry date or MRP typed wrong on the purchase.
const editing = ref<Row | null>(null);
const form = useForm({ expiry_date: '', mrp: '' });

function openEdit(row: Row): void {
    editing.value = row;
    form.clearErrors();
    form.expiry_date = row.expiry_date ?? '';
    form.mrp = row.mrp === null ? '' : String(Number(row.mrp));
}

function saveEdit(): void {
    if (!editing.value) return;
    form.transform((data) => ({
        ...data,
        mrp: data.mrp === '' ? null : data.mrp,
    })).put(updateBatch(editing.value.id).url, {
        preserveScroll: true,
        onSuccess: () => (editing.value = null),
    });
}
</script>

<template>
    <Head :title="t('Expiry')" />

    <div class="mx-auto flex w-full max-w-7xl flex-col gap-5 p-4 md:p-6">
        <header class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1
                    class="flex items-center gap-2 text-2xl font-extrabold tracking-tight"
                >
                    <CalendarClock class="size-6 text-primary" />{{
                        t('Expiry')
                    }}
                </h1>
                <p class="text-sm text-muted-foreground">
                    {{
                        t(
                            'Batches on hand in this store, nearest expiry first. Expired goods are never billed.',
                        )
                    }}
                </p>
            </div>
            <Button variant="outline" as-child
                ><Link :href="movements()"
                    ><History class="size-4" />{{ t('Movements') }}</Link
                ></Button
            >
        </header>

        <div class="grid grid-cols-3 gap-2 sm:gap-3">
            <button
                type="button"
                class="rounded-xl border bg-card p-3 text-left shadow-xs hover:bg-muted/40 sm:p-4"
                :class="show === 'expired' ? 'ring-2 ring-destructive' : ''"
                data-test="expired"
                @click="toggle('expired')"
            >
                <p
                    class="text-[11px] leading-tight font-semibold tracking-wide text-muted-foreground uppercase sm:text-xs"
                >
                    {{ t('Expired') }}
                </p>
                <p
                    class="text-xl font-extrabold text-destructive tabular-nums sm:text-2xl"
                >
                    {{ summary.expired.count }}
                </p>
                <p class="text-xs text-muted-foreground tabular-nums">
                    {{ money(summary.expired.value) }}
                </p>
            </button>
            <button
                type="button"
                class="rounded-xl border bg-card p-3 text-left shadow-xs hover:bg-muted/40 sm:p-4"
                :class="show === '30' ? 'ring-2 ring-saffron' : ''"
                @click="toggle('30')"
            >
                <p
                    class="text-[11px] leading-tight font-semibold tracking-wide text-muted-foreground uppercase sm:text-xs"
                >
                    {{ t('Expiring in 30 days') }}
                </p>
                <p
                    class="text-xl font-extrabold text-saffron tabular-nums sm:text-2xl"
                >
                    {{ summary.within30.count }}
                </p>
                <p class="text-xs text-muted-foreground tabular-nums">
                    {{ money(summary.within30.value) }}
                </p>
            </button>
            <button
                type="button"
                class="rounded-xl border bg-card p-3 text-left shadow-xs hover:bg-muted/40 sm:p-4"
                :class="show === '90' ? 'ring-2 ring-primary' : ''"
                @click="toggle('90')"
            >
                <p
                    class="text-[11px] leading-tight font-semibold tracking-wide text-muted-foreground uppercase sm:text-xs"
                >
                    {{ t('Expiring in 90 days') }}
                </p>
                <p class="text-xl font-extrabold tabular-nums sm:text-2xl">
                    {{ summary.within90.count }}
                </p>
                <p class="text-xs text-muted-foreground tabular-nums">
                    {{ money(summary.within90.value) }}
                </p>
            </button>
        </div>

        <div class="flex flex-wrap items-center gap-3">
            <div class="relative min-w-60 flex-1">
                <Search
                    class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                />
                <Input
                    v-model="search"
                    type="search"
                    class="pl-9"
                    :placeholder="t('Product, code or batch number')"
                />
            </div>
            <select
                v-model="show"
                class="h-9 rounded-md border border-input bg-card px-3 text-sm"
                :aria-label="t('Show')"
            >
                <option value="all">{{ t('All batches') }}</option>
                <option value="expired">{{ t('Expired') }}</option>
                <option value="30">{{ t('Expiring in 30 days') }}</option>
                <option value="60">{{ t('Expiring in 60 days') }}</option>
                <option value="90">{{ t('Expiring in 90 days') }}</option>
            </select>
        </div>

        <div class="overflow-x-auto rounded-xl border bg-card shadow-xs">
            <table class="w-full min-w-[820px] text-sm">
                <thead
                    class="bg-muted/60 text-left text-xs tracking-wide text-muted-foreground uppercase"
                >
                    <tr>
                        <th class="px-4 py-3">{{ t('Product') }}</th>
                        <th class="px-4 py-3">{{ t('Batch') }}</th>
                        <th class="px-4 py-3">{{ t('Expiry') }}</th>
                        <th class="px-4 py-3 text-right">{{ t('On hand') }}</th>
                        <th class="px-4 py-3 text-right">MRP</th>
                        <th class="px-4 py-3 text-right">{{ t('Value') }}</th>
                        <th class="w-24 px-4 py-3"></th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <tr v-for="r in rows.data" :key="r.id">
                        <td class="px-4 py-2.5">
                            <Link
                                :href="
                                    movements({
                                        query: { product: r.product_id },
                                    })
                                "
                                class="font-semibold hover:underline"
                                >{{ name(r) }}</Link
                            >
                            <p class="text-xs text-muted-foreground">
                                {{ r.code }}
                            </p>
                        </td>
                        <td class="px-4 py-2.5 font-mono font-semibold">
                            {{ r.batch_no }}
                            <span
                                v-if="r.corrected_at"
                                class="block font-sans text-[11px] font-normal text-muted-foreground"
                                >{{
                                    t('Corrected :date', {
                                        date: formatDate(
                                            r.corrected_at,
                                            locale,
                                        ),
                                    })
                                }}</span
                            >
                        </td>
                        <td class="px-4 py-2.5 whitespace-nowrap">
                            {{ formatDate(r.expiry_date, locale) }}
                            <span
                                class="mt-0.5 block w-fit rounded-full px-2 py-0.5 text-xs font-semibold"
                                :class="state(r).class"
                                >{{ state(r).label }}</span
                            >
                        </td>
                        <td
                            class="px-4 py-2.5 text-right font-semibold tabular-nums"
                        >
                            {{ formatQuantity(r.qty, r.decimals) }}
                            <span class="font-normal text-muted-foreground">{{
                                r.unit
                            }}</span>
                        </td>
                        <td class="px-4 py-2.5 text-right tabular-nums">
                            {{ r.mrp === null ? '—' : money(r.mrp) }}
                        </td>
                        <td
                            class="px-4 py-2.5 text-right font-semibold tabular-nums"
                        >
                            {{ money(r.value) }}
                        </td>
                        <td class="px-4 py-2.5 text-right whitespace-nowrap">
                            <Button
                                v-if="(r.days_left ?? 0) < 0"
                                variant="ghost"
                                size="icon"
                                as-child
                                :aria-label="t('Write off')"
                                :title="t('Write off')"
                                ><Link
                                    :href="
                                        newAdjustment({
                                            query: {
                                                kind: 'wastage',
                                                product: r.product_id,
                                            },
                                        })
                                    "
                                    ><Trash2
                                        class="size-4 text-destructive" /></Link
                            ></Button>
                            <Button
                                variant="ghost"
                                size="icon"
                                :aria-label="t('Correct expiry or MRP')"
                                :title="t('Correct expiry or MRP')"
                                @click="openEdit(r)"
                                ><PencilLine class="size-4"
                            /></Button>
                        </td>
                    </tr>
                    <tr v-if="rows.data.length === 0">
                        <td
                            colspan="7"
                            class="px-4 py-12 text-center text-muted-foreground"
                        >
                            <template v-if="search || show !== 'all'">{{
                                t('No matches. Try another word.')
                            }}</template>
                            <template v-else>{{
                                t(
                                    'No batches on hand. Batches come in with purchases of products that keep batch and expiry.',
                                )
                            }}</template>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <Pagination :links="rows.links" :last-page="rows.last_page" />
    </div>

    <Dialog
        :open="editing !== null"
        @update:open="(open) => !open && (editing = null)"
    >
        <DialogContent class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle>{{
                    t('Correct batch :batch', {
                        batch: editing?.batch_no ?? '',
                    })
                }}</DialogTitle>
                <DialogDescription>
                    {{
                        t(
                            'For a date or MRP typed wrong on the purchase. The change is kept with your name.',
                        )
                    }}
                </DialogDescription>
            </DialogHeader>
            <div class="grid gap-4">
                <div class="grid gap-1.5">
                    <Label for="batch-expiry">{{ t('Expiry date') }}</Label>
                    <Input
                        id="batch-expiry"
                        v-model="form.expiry_date"
                        type="date"
                        required
                    />
                    <InputError :message="form.errors.expiry_date" />
                </div>
                <div class="grid gap-1.5">
                    <Label for="batch-mrp">MRP</Label>
                    <Input
                        id="batch-mrp"
                        v-model="form.mrp"
                        inputmode="decimal"
                        class="tabular-nums"
                    />
                    <InputError :message="form.errors.mrp" />
                </div>
                <InputError
                    :message="(form.errors as Record<string, string>).batch"
                />
            </div>
            <DialogFooter>
                <Button variant="outline" @click="editing = null">{{
                    t('Cancel')
                }}</Button>
                <Button :disabled="form.processing" @click="saveEdit">{{
                    t('Save')
                }}</Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
