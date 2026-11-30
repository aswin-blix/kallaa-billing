<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import {
    AlertTriangle,
    CheckCircle2,
    Download,
    FilePlus2,
    RefreshCw,
    Upload,
} from '@lucide/vue';
import { ref } from 'vue';
import InputError from '@/components/InputError.vue';
import Pagination from '@/components/Pagination.vue';
import { Button } from '@/components/ui/button';
import { useTrans } from '@/composables/useTrans';
import { formatMoney } from '@/lib/format';
import {
    importCommit,
    importMethod,
    importPreview,
    importTemplate,
    index,
} from '@/routes/products';

type PreviewRow = {
    line: number;
    action: 'create' | 'update' | 'error';
    errors: string[];
    data: {
        code: string;
        name: string;
        name_ta: string;
        category: string;
        brand: string;
        unit: string;
        selling_price: string | null;
        mrp: string | null;
        gst_rate: string;
    };
};

const props = defineProps<{
    token: string | null;
    preview: {
        unknownHeaders: string[];
        summary: { create: number; update: number; error: number };
        fileName: string;
    } | null;
    rows: {
        data: PreviewRow[];
        links: { url: string | null; label: string; active: boolean }[];
        last_page: number;
        total: number;
    } | null;
    show: 'all' | 'error';
    columns: string[];
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Products', href: index() },
            { title: 'Upload Excel', href: importMethod() },
        ],
    },
});

const { t, locale } = useTrans();

const form = useForm({ file: null as File | null });
const dragging = ref(false);
const committing = ref(false);

function pick(file: File | undefined): void {
    if (!file) return;
    form.file = file;
    form.post(importPreview().url, { forceFormData: true });
}

function onDrop(event: DragEvent): void {
    dragging.value = false;
    pick(event.dataTransfer?.files?.[0]);
}

// Rows come a page at a time; the filter runs on the server so it covers the whole file.
function filter(show: 'all' | 'error'): void {
    if (!props.token || show === props.show) return;
    router.get(
        importMethod({ query: { token: props.token, show } }),
        {},
        { preserveScroll: true, preserveState: true },
    );
}

function commit(): void {
    if (!props.token) return;
    committing.value = true;
    router.post(
        importCommit(props.token),
        {},
        { onFinish: () => (committing.value = false) },
    );
}
</script>

<template>
    <Head :title="t('Upload Excel')" />

    <div class="mx-auto flex w-full max-w-6xl flex-col gap-5 p-4 md:p-6">
        <header class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="text-2xl font-extrabold tracking-tight">
                    {{ t('Upload products from Excel') }}
                </h1>
                <p class="text-sm text-muted-foreground">
                    {{
                        t(
                            'Add new products or update prices in one go. Nothing is saved until you check the preview.',
                        )
                    }}
                </p>
            </div>
            <Button variant="outline" as-child
                ><a :href="importTemplate().url"
                    ><Download class="size-4" />{{ t('Download template') }}</a
                ></Button
            >
        </header>

        <label
            v-if="!preview"
            class="flex cursor-pointer flex-col items-center gap-3 rounded-xl border-2 border-dashed bg-card p-10 text-center transition"
            :class="dragging ? 'border-primary bg-primary/5' : ''"
            @dragover.prevent="dragging = true"
            @dragleave="dragging = false"
            @drop.prevent="onDrop"
        >
            <Upload class="size-10 text-primary" />
            <span class="text-lg font-bold">{{
                form.processing
                    ? t('Reading your file…')
                    : t('Drop your .xlsx or .csv file here, or click to choose')
            }}</span>
            <span class="max-w-xl text-sm text-muted-foreground"
                >{{
                    t(
                        'The first row must have column names. Recognised columns:',
                    )
                }}
                <span class="font-mono text-xs">{{
                    columns.join(', ')
                }}</span></span
            >
            <input
                type="file"
                accept=".xlsx,.csv,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                class="sr-only"
                :disabled="form.processing"
                @change="pick(($event.target as HTMLInputElement).files?.[0])"
            />
            <InputError :message="form.errors.file" />
        </label>

        <template v-else>
            <section class="grid gap-3 sm:grid-cols-3">
                <div
                    class="flex items-center gap-3 rounded-xl border bg-card p-4"
                >
                    <FilePlus2 class="size-6 text-primary" />
                    <div>
                        <p class="text-2xl font-extrabold tabular-nums">
                            {{ preview.summary.create }}
                        </p>
                        <p class="text-sm text-muted-foreground">
                            {{ t('new products') }}
                        </p>
                    </div>
                </div>
                <div
                    class="flex items-center gap-3 rounded-xl border bg-card p-4"
                >
                    <RefreshCw class="size-6 text-saffron" />
                    <div>
                        <p class="text-2xl font-extrabold tabular-nums">
                            {{ preview.summary.update }}
                        </p>
                        <p class="text-sm text-muted-foreground">
                            {{ t('existing products updated') }}
                        </p>
                    </div>
                </div>
                <div
                    class="flex items-center gap-3 rounded-xl border p-4"
                    :class="
                        preview.summary.error
                            ? 'border-destructive/40 bg-destructive/5'
                            : 'bg-card'
                    "
                >
                    <AlertTriangle
                        class="size-6"
                        :class="
                            preview.summary.error
                                ? 'text-destructive'
                                : 'text-muted-foreground'
                        "
                    />
                    <div>
                        <p class="text-2xl font-extrabold tabular-nums">
                            {{ preview.summary.error }}
                        </p>
                        <p class="text-sm text-muted-foreground">
                            {{ t('rows with problems (skipped)') }}
                        </p>
                    </div>
                </div>
            </section>

            <p
                v-if="preview.unknownHeaders.length"
                class="text-sm text-muted-foreground"
            >
                {{
                    t('Ignored columns: :cols', {
                        cols: preview.unknownHeaders.join(', '),
                    })
                }}
            </p>

            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="flex rounded-lg border bg-card p-0.5 text-sm">
                    <button
                        type="button"
                        class="rounded-md px-3 py-1.5 font-semibold"
                        :class="
                            show === 'all'
                                ? 'bg-primary text-primary-foreground'
                                : 'text-muted-foreground'
                        "
                        @click="filter('all')"
                    >
                        {{ t('All rows') }}
                    </button>
                    <button
                        type="button"
                        class="rounded-md px-3 py-1.5 font-semibold"
                        :class="
                            show === 'error'
                                ? 'bg-primary text-primary-foreground'
                                : 'text-muted-foreground'
                        "
                        @click="filter('error')"
                    >
                        {{ t('Problems only') }}
                    </button>
                </div>
                <div class="flex gap-2">
                    <Button
                        variant="outline"
                        @click="router.get(importMethod())"
                        >{{ t('Choose another file') }}</Button
                    >
                    <Button
                        :disabled="
                            committing ||
                            preview.summary.create + preview.summary.update ===
                                0
                        "
                        data-test="commit-import"
                        @click="commit"
                        ><CheckCircle2 class="size-4" />{{
                            t('Save :count products', {
                                count:
                                    preview.summary.create +
                                    preview.summary.update,
                            })
                        }}</Button
                    >
                </div>
            </div>

            <div class="overflow-x-auto rounded-xl border bg-card shadow-xs">
                <table class="w-full min-w-[820px] text-sm">
                    <thead
                        class="bg-muted/60 text-left text-xs tracking-wide text-muted-foreground uppercase"
                    >
                        <tr>
                            <th class="px-3 py-3">{{ t('Line') }}</th>
                            <th class="px-3 py-3">{{ t('Result') }}</th>
                            <th class="px-3 py-3">{{ t('Product') }}</th>
                            <th class="px-3 py-3">{{ t('Category') }}</th>
                            <th class="px-3 py-3">{{ t('Unit') }}</th>
                            <th class="px-3 py-3 text-right">
                                {{ t('Sell') }}
                            </th>
                            <th class="px-3 py-3 text-right">MRP</th>
                            <th class="px-3 py-3 text-right">GST</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr
                            v-for="row in rows?.data ?? []"
                            :key="row.line"
                            :class="
                                row.action === 'error' ? 'bg-destructive/5' : ''
                            "
                        >
                            <td
                                class="px-3 py-2 text-muted-foreground tabular-nums"
                            >
                                {{ row.line }}
                            </td>
                            <td class="px-3 py-2">
                                <span
                                    v-if="row.action === 'create'"
                                    class="rounded-full bg-primary/10 px-2 py-0.5 text-xs font-semibold text-primary"
                                    >{{ t('New') }}</span
                                >
                                <span
                                    v-else-if="row.action === 'update'"
                                    class="rounded-full bg-saffron/15 px-2 py-0.5 text-xs font-semibold text-saffron"
                                    >{{ t('Update') }}</span
                                >
                                <span
                                    v-else
                                    class="rounded-full bg-destructive/10 px-2 py-0.5 text-xs font-semibold text-destructive"
                                    >{{ t('Skip') }}</span
                                >
                            </td>
                            <td class="px-3 py-2">
                                <span class="font-semibold">{{
                                    row.data.name || '—'
                                }}</span>
                                <span
                                    class="block text-xs text-muted-foreground"
                                    >{{ row.data.code || t('new code')
                                    }}<template v-if="row.data.name_ta">
                                        ·
                                        <span lang="ta">{{
                                            row.data.name_ta
                                        }}</span></template
                                    ></span
                                >
                                <ul
                                    v-if="row.errors.length"
                                    class="mt-1 list-disc pl-4 text-xs text-destructive"
                                >
                                    <li v-for="e in row.errors" :key="e">
                                        {{ e }}
                                    </li>
                                </ul>
                            </td>
                            <td class="px-3 py-2">
                                {{ row.data.category || '—' }}
                            </td>
                            <td class="px-3 py-2">
                                {{ row.data.unit || '—' }}
                            </td>
                            <td class="px-3 py-2 text-right tabular-nums">
                                {{
                                    formatMoney(row.data.selling_price, locale)
                                }}
                            </td>
                            <td class="px-3 py-2 text-right tabular-nums">
                                {{ formatMoney(row.data.mrp, locale) }}
                            </td>
                            <td class="px-3 py-2 text-right tabular-nums">
                                {{ row.data.gst_rate }}%
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <Pagination
                v-if="rows"
                :links="rows.links"
                :last-page="rows.last_page"
            />
        </template>
    </div>
</template>
