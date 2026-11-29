<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Factory, Plus } from '@lucide/vue';
import { ref, watch } from 'vue';
import Pagination from '@/components/Pagination.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/composables/useTrans';
import { formatDate, formatMoney } from '@/lib/format';
import { create, index, show } from '@/routes/processing';

type Row = {
    id: string;
    number: string;
    processed_on: string;
    inputs: (string | null)[];
    outputs: (string | null)[];
    input_value: string;
    yield_pct: string;
    by: string | null;
};

const props = defineProps<{
    processings: {
        data: Row[];
        last_page: number;
        links: { url: string | null; label: string; active: boolean }[];
    };
    filters: { from: string; to: string };
    summary: { count: number; value: string };
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Processing / yield', href: index() }] },
});

const { t, locale } = useTrans();
const money = (v: string | number) => formatMoney(v, locale.value);

const from = ref(props.filters.from);
const to = ref(props.filters.to);
watch([from, to], () =>
    router.get(
        index(),
        { from: from.value || undefined, to: to.value || undefined },
        { preserveState: true, preserveScroll: true, replace: true },
    ),
);
</script>

<template>
    <Head :title="t('Processing / yield')" />

    <div class="mx-auto flex w-full max-w-6xl flex-col gap-5 p-4 md:p-6">
        <header class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1
                    class="flex items-center gap-2 text-2xl font-extrabold tracking-tight"
                >
                    <Factory class="size-6 text-primary" />{{
                        t('Processing / yield')
                    }}
                </h1>
                <p class="text-sm text-muted-foreground">
                    {{
                        t(
                            'Raw items turned into finished ones, with the yield and where the cost went.',
                        )
                    }}
                </p>
            </div>
            <Button as-child data-test="new-processing">
                <Link :href="create()"
                    ><Plus class="size-4" />{{ t('New processing') }}</Link
                >
            </Button>
        </header>

        <div class="flex flex-wrap items-center gap-3">
            <Input
                v-model="from"
                type="date"
                class="w-40"
                :aria-label="t('From')"
            />
            <Input
                v-model="to"
                type="date"
                class="w-40"
                :aria-label="t('To')"
            />
            <span class="ml-auto text-sm text-muted-foreground">
                {{
                    t(':count entries · cost processed :value', {
                        count: summary.count,
                        value: money(summary.value),
                    })
                }}
            </span>
        </div>

        <div class="overflow-x-auto rounded-xl border bg-card shadow-xs">
            <table class="w-full min-w-[720px] text-sm">
                <thead
                    class="bg-muted/60 text-left text-xs tracking-wide text-muted-foreground uppercase"
                >
                    <tr>
                        <th class="px-4 py-3">{{ t('Date') }}</th>
                        <th class="px-4 py-3">{{ t('Used') }}</th>
                        <th class="px-4 py-3">{{ t('Made') }}</th>
                        <th class="px-4 py-3 text-right">{{ t('Cost') }}</th>
                        <th class="px-4 py-3 text-right">{{ t('Yield') }}</th>
                        <th class="px-4 py-3">{{ t('By') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <tr
                        v-for="p in processings.data"
                        :key="p.id"
                        class="cursor-pointer hover:bg-muted/40"
                        @click="router.visit(show(p.id))"
                    >
                        <td class="px-4 py-2.5 whitespace-nowrap">
                            {{ formatDate(p.processed_on, locale) }}
                            <Link
                                :href="show(p.id)"
                                class="block font-mono text-xs text-primary hover:underline"
                                >{{ p.number }}</Link
                            >
                        </td>
                        <td class="px-4 py-2.5">{{ p.inputs.join(', ') }}</td>
                        <td class="px-4 py-2.5">{{ p.outputs.join(', ') }}</td>
                        <td class="px-4 py-2.5 text-right tabular-nums">
                            {{ money(p.input_value) }}
                        </td>
                        <td
                            class="px-4 py-2.5 text-right font-semibold tabular-nums"
                        >
                            {{ Number(p.yield_pct).toFixed(1) }}%
                        </td>
                        <td class="px-4 py-2.5 text-muted-foreground">
                            {{ p.by ?? '—' }}
                        </td>
                    </tr>
                    <tr v-if="!processings.data.length">
                        <td
                            colspan="6"
                            class="px-4 py-12 text-center text-muted-foreground"
                        >
                            {{ t('No processing in this period.') }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <Pagination
            :links="processings.links"
            :last-page="processings.last_page"
        />
    </div>
</template>
