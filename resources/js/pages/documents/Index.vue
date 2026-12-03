<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { FilePlus2, Plus, Search } from '@lucide/vue';
import { ref, watch } from 'vue';
import Pagination from '@/components/Pagination.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/composables/useTrans';
import {
    DOCUMENT_KINDS,
    documentLabel,
    documentPlural,
    statusLabel,
} from '@/lib/documents';
import type { DocumentKind, DocumentStatus } from '@/lib/documents';
import { formatDate, formatMoney } from '@/lib/format';
import { create, index, show } from '@/routes/documents';
import { create as newInvoice } from '@/routes/invoices';

type Row = {
    id: string;
    number: string;
    status: DocumentStatus;
    doc_date: string;
    valid_until: string | null;
    customer: string | null;
    items: number;
    grand_total: string;
};

const props = defineProps<{
    documents: {
        data: Row[];
        last_page: number;
        links: { url: string | null; label: string; active: boolean }[];
    };
    filters: { kind: DocumentKind; search: string; status: string };
    openCounts: Record<DocumentKind, number>;
}>();

const { t, locale } = useTrans();
const today = new Date().toLocaleDateString('en-CA');
const search = ref(props.filters.search);
let timer: ReturnType<typeof setTimeout> | undefined;

function reload(changes: Record<string, string>): void {
    router.get(
        index().url,
        {
            kind: props.filters.kind,
            search: search.value || undefined,
            status:
                props.filters.status === 'all'
                    ? undefined
                    : props.filters.status,
            ...changes,
        },
        { preserveState: true, preserveScroll: true, replace: true },
    );
}

watch(search, () => {
    clearTimeout(timer);
    timer = setTimeout(() => reload({}), 300);
});

const statusClass = (row: Row): string => {
    const label = statusLabel(row.status, row.valid_until, today);
    if (label === 'Open') return 'bg-primary/10 text-primary';
    if (label === 'Cancelled') return 'bg-destructive/10 text-destructive';
    if (label === 'Expired') return 'bg-saffron/15 text-saffron';
    return 'bg-muted text-muted-foreground';
};
</script>

<template>
    <Head :title="t(documentPlural(filters.kind))" />

    <div class="mx-auto flex w-full max-w-6xl flex-col gap-5 p-4 md:p-6">
        <header class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h1 class="text-2xl font-extrabold tracking-tight">
                    {{ t('Quotes, orders & challans') }}
                </h1>
                <p class="text-sm text-muted-foreground">
                    {{
                        t(
                            'Start with a quotation, then make the order, challan or bill from it in one click.',
                        )
                    }}
                </p>
            </div>
            <div class="flex flex-wrap gap-2">
                <Button variant="outline" as-child
                    ><Link :href="newInvoice()" data-test="new-invoice"
                        ><FilePlus2 class="size-4" />{{
                            t('New invoice')
                        }}</Link
                    ></Button
                >
                <Button as-child
                    ><Link
                        :href="create({ query: { kind: filters.kind } })"
                        data-test="new-document"
                        ><Plus class="size-4" />{{
                            t('New :document', {
                                document: t(
                                    documentLabel(filters.kind),
                                ).toLowerCase(),
                            })
                        }}</Link
                    ></Button
                >
            </div>
        </header>

        <nav
            class="flex gap-1 overflow-x-auto rounded-xl border bg-card p-1 shadow-xs"
            :aria-label="t('Document type')"
        >
            <button
                v-for="k in DOCUMENT_KINDS"
                :key="k"
                type="button"
                class="flex flex-1 items-center justify-center gap-2 rounded-lg px-3 py-2 text-sm font-semibold whitespace-nowrap"
                :class="
                    filters.kind === k
                        ? 'bg-primary text-primary-foreground'
                        : 'text-muted-foreground hover:bg-muted'
                "
                :data-test="`tab-${k}`"
                @click="reload({ kind: k, status: '' })"
            >
                {{ t(documentPlural(k)) }}
                <span
                    v-if="openCounts[k]"
                    class="rounded-full px-1.5 text-xs"
                    :class="
                        filters.kind === k
                            ? 'bg-primary-foreground/20'
                            : 'bg-muted-foreground/15'
                    "
                    >{{ openCounts[k] }}</span
                >
            </button>
        </nav>

        <div class="flex flex-wrap items-center gap-2">
            <div class="relative min-w-56 flex-1">
                <Search
                    class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                />
                <Input
                    v-model="search"
                    type="search"
                    class="pl-9"
                    :placeholder="t('Search number, customer or phone')"
                />
            </div>
            <select
                :value="filters.status"
                class="h-9 rounded-md border border-input bg-card px-3 text-sm"
                :aria-label="t('Status')"
                @change="
                    reload({
                        status:
                            ($event.target as HTMLSelectElement).value === 'all'
                                ? ''
                                : ($event.target as HTMLSelectElement).value,
                    })
                "
            >
                <option value="all">{{ t('All') }}</option>
                <option value="open">{{ t('Open') }}</option>
                <option value="done">{{ t('Done') }}</option>
                <option value="cancelled">{{ t('Cancelled') }}</option>
            </select>
        </div>

        <div class="overflow-x-auto rounded-xl border bg-card shadow-xs">
            <table class="w-full min-w-[640px] text-sm">
                <thead
                    class="border-b text-left text-xs tracking-wide text-muted-foreground uppercase"
                >
                    <tr>
                        <th class="px-4 py-2.5">{{ t('Date') }}</th>
                        <th class="px-4 py-2.5">{{ t('Number') }}</th>
                        <th class="px-4 py-2.5">{{ t('Customer') }}</th>
                        <th class="px-4 py-2.5 text-right">{{ t('Items') }}</th>
                        <th class="px-4 py-2.5 text-right">{{ t('Total') }}</th>
                        <th class="px-4 py-2.5">{{ t('Status') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <tr
                        v-for="d in documents.data"
                        :key="d.id"
                        class="cursor-pointer hover:bg-muted/30"
                        @click="router.visit(show(d.id))"
                    >
                        <td class="px-4 py-2.5 whitespace-nowrap">
                            {{ formatDate(d.doc_date, locale) }}
                        </td>
                        <td class="px-4 py-2.5 font-mono text-xs">
                            {{ d.number }}
                        </td>
                        <td class="px-4 py-2.5">{{ d.customer ?? '—' }}</td>
                        <td class="px-4 py-2.5 text-right tabular-nums">
                            {{ d.items }}
                        </td>
                        <td
                            class="px-4 py-2.5 text-right font-semibold tabular-nums"
                        >
                            {{ formatMoney(d.grand_total, locale) }}
                        </td>
                        <td class="px-4 py-2.5">
                            <span
                                class="rounded-full px-2 py-0.5 text-xs font-semibold"
                                :class="statusClass(d)"
                                >{{
                                    t(
                                        statusLabel(
                                            d.status,
                                            d.valid_until,
                                            today,
                                        ),
                                    )
                                }}</span
                            >
                        </td>
                    </tr>
                    <tr v-if="documents.data.length === 0">
                        <td
                            colspan="6"
                            class="px-4 py-12 text-center text-muted-foreground"
                        >
                            {{ t('Nothing here yet.') }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <Pagination :links="documents.links" :last-page="documents.last_page" />
    </div>
</template>
