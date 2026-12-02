<script setup lang="ts">
import { useTrans } from '@/composables/useTrans';
import { formatDate, formatMoney, formatQuantity } from '@/lib/format';

export type GstColumn = {
    key: string;
    label: string;
    type: 'text' | 'date' | 'money' | 'qty' | 'int' | 'pct';
    total: boolean;
};
export type GstRow = Record<string, string | number | boolean | null>;

defineProps<{
    columns: GstColumn[];
    rows: GstRow[];
    totals?: Record<string, string>;
}>();

const { t, locale } = useTrans();

function cell(column: GstColumn, value: unknown): string {
    if (value === null || value === undefined || value === '') return '';
    switch (column.type) {
        case 'money':
            return formatMoney(value as string, locale.value, false);
        case 'qty':
            return formatQuantity(
                value as string,
                Number(value) % 1 === 0 ? 0 : 3,
            );
        case 'int':
            return formatQuantity(value as string, 0);
        case 'pct':
            return String(Number(value));
        case 'date':
            return formatDate(value as string, locale.value);
        default:
            return String(value);
    }
}
const numeric = (c: GstColumn) => c.type !== 'text' && c.type !== 'date';
</script>

<template>
    <div class="overflow-x-auto rounded-xl border bg-card shadow-xs">
        <table class="w-full text-sm">
            <thead
                class="bg-muted/60 text-left text-xs tracking-wide text-muted-foreground uppercase"
            >
                <tr>
                    <th
                        v-for="c in columns"
                        :key="c.key"
                        class="px-3 py-3 whitespace-nowrap"
                        :class="numeric(c) ? 'text-right' : ''"
                    >
                        {{ t(c.label) }}
                    </th>
                </tr>
            </thead>
            <tbody class="divide-y">
                <tr v-for="(row, i) in rows" :key="i" class="hover:bg-muted/30">
                    <td
                        v-for="c in columns"
                        :key="c.key"
                        class="px-3 py-2"
                        :class="[
                            numeric(c)
                                ? 'text-right whitespace-nowrap tabular-nums'
                                : '',
                            c.type === 'money' && Number(row[c.key]) < 0
                                ? 'text-destructive'
                                : '',
                        ]"
                    >
                        <slot :name="c.key" :row="row" :value="row[c.key]">
                            {{ cell(c, row[c.key]) }}
                        </slot>
                    </td>
                </tr>
                <tr v-if="!rows.length">
                    <td
                        :colspan="columns.length"
                        class="px-4 py-8 text-center text-muted-foreground"
                    >
                        {{ t('Nothing here for this period.') }}
                    </td>
                </tr>
            </tbody>
            <tfoot
                v-if="rows.length && totals && Object.keys(totals).length"
                class="border-t-2 border-foreground/20 bg-muted/40 font-bold"
            >
                <tr>
                    <td
                        v-for="(c, i) in columns"
                        :key="c.key"
                        class="px-3 py-2.5"
                        :class="
                            numeric(c)
                                ? 'text-right whitespace-nowrap tabular-nums'
                                : ''
                        "
                    >
                        <template v-if="totals[c.key] !== undefined">{{
                            cell(c, totals[c.key])
                        }}</template>
                        <template v-else-if="i === 0">{{
                            t('Total')
                        }}</template>
                    </td>
                </tr>
            </tfoot>
        </table>
    </div>
</template>
