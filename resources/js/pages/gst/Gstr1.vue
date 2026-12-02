<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { Download, FileSpreadsheet } from '@lucide/vue';
import { ref } from 'vue';
import GstHeader from '@/components/gst/GstHeader.vue';
import type { GstInfo, GstPeriod } from '@/components/gst/GstHeader.vue';
import GstTable from '@/components/gst/GstTable.vue';
import type { GstColumn, GstRow } from '@/components/gst/GstTable.vue';
import { Button } from '@/components/ui/button';
import { useTrans } from '@/composables/useTrans';
import { excel, gstr1, gstr1Json, index } from '@/routes/gst';

type Sheet = {
    key: string;
    title: string;
    note: string | null;
    columns: GstColumn[];
    rows: GstRow[];
    row_count: number;
    totals: Record<string, string>;
};

const props = defineProps<{
    gst: GstInfo;
    period: GstPeriod;
    periods: { month: string; label: string }[];
    canEdit: boolean;
    sheets: Sheet[];
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'GST filing', href: index() },
            { title: 'Sales return (GSTR-1)', href: gstr1() },
        ],
    },
});

const { t } = useTrans();
const open = ref(props.sheets[0]?.key ?? '');
const query = () => ({ query: { month: props.period.month } });
</script>

<template>
    <Head :title="t('Sales return (GSTR-1)')" />

    <div class="mx-auto flex w-full max-w-7xl flex-col gap-4 p-4 md:p-6">
        <GstHeader
            :gst="gst"
            :period="period"
            :periods="periods"
            current="gstr1"
        />

        <div class="flex flex-wrap items-center justify-between gap-3">
            <p class="max-w-3xl text-sm text-muted-foreground">
                {{
                    t(
                        'These are the tables of GSTR-1 for the period, worked out from your bills. Download the file and upload it on the GST portal, or type the figures there.',
                    )
                }}
            </p>
            <div class="flex gap-2">
                <Button as-child data-test="gstr1-json">
                    <a :href="gstr1Json(query()).url"
                        ><Download class="size-4" />{{
                            t('File for the GST portal')
                        }}</a
                    >
                </Button>
                <Button variant="outline" as-child data-test="gst-excel">
                    <a :href="excel(query()).url"
                        ><FileSpreadsheet class="size-4" />{{ t('Excel') }}</a
                    >
                </Button>
            </div>
        </div>

        <div class="flex flex-wrap gap-1">
            <button
                v-for="s in sheets"
                :key="s.key"
                type="button"
                class="rounded-full border px-3 py-1.5 text-sm"
                :class="
                    s.key === open
                        ? 'border-primary bg-primary/10 font-semibold text-primary'
                        : 'hover:border-primary/40'
                "
                :data-test="`gstr1-sheet-${s.key}`"
                @click="open = s.key"
            >
                {{ t(s.title) }}
                <span class="text-muted-foreground">({{ s.row_count }})</span>
            </button>
        </div>

        <template v-for="s in sheets" :key="s.key">
            <section v-if="s.key === open" class="flex flex-col gap-2">
                <p v-if="s.note" class="text-sm text-muted-foreground">
                    {{ t(s.note) }}
                </p>
                <GstTable
                    :columns="s.columns"
                    :rows="s.rows"
                    :totals="s.totals"
                />
                <p
                    v-if="s.row_count > s.rows.length"
                    class="text-sm font-semibold text-destructive"
                >
                    {{
                        t(
                            'Only the first :shown of :count lines are shown. The downloads have all of them.',
                            { shown: s.rows.length, count: s.row_count },
                        )
                    }}
                </p>
            </section>
        </template>
    </div>
</template>
