<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { useTrans } from '@/composables/useTrans';
import { gstr1, index, itc } from '@/routes/gst';

export type GstInfo = {
    status: 'regular' | 'composition' | 'unregistered';
    gstin: string | null;
    scheme: 'regular' | 'composition';
    filing: 'monthly' | 'quarterly';
    above_5cr: boolean;
    stores: string[];
    hidden_stores: number;
    einvoice_enabled?: boolean;
    legal_name?: string | null;
    einvoice_live?: boolean;
};
export type GstPeriod = {
    month: string;
    label: string;
    from: string;
    to: string;
    quarterly: boolean;
    over: boolean;
};

const props = defineProps<{
    gst: GstInfo;
    period: GstPeriod;
    periods: { month: string; label: string }[];
    current: 'index' | 'gstr1' | 'itc';
}>();

const { t } = useTrans();

const pages = {
    index: { title: 'Overview', route: index },
    gstr1: { title: 'Sales return (GSTR-1)', route: gstr1 },
    itc: { title: 'Input credit', route: itc },
} as const;

function change(event: Event): void {
    router.get(
        pages[props.current].route(),
        { month: (event.target as HTMLSelectElement).value },
        { preserveScroll: true },
    );
}
</script>

<template>
    <header class="flex flex-col gap-3">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <h1 class="text-2xl font-extrabold tracking-tight">
                    {{ t('GST filing') }}
                </h1>
                <p class="text-sm text-muted-foreground">
                    <template v-if="gst.gstin"
                        >GSTIN {{ gst.gstin }} ·
                    </template>
                    {{ gst.stores.join(', ') }}
                </p>
            </div>
            <label class="flex items-center gap-2 text-sm">
                <span class="text-muted-foreground">{{
                    t('Return period')
                }}</span>
                <select
                    :value="period.month"
                    class="h-9 rounded-md border border-input bg-card px-3 text-sm font-semibold"
                    data-test="gst-period"
                    @change="change"
                >
                    <option
                        v-for="p in periods"
                        :key="p.month"
                        :value="p.month"
                    >
                        {{ p.label }}
                    </option>
                </select>
            </label>
        </div>
        <nav
            v-if="gst.status === 'regular'"
            class="flex flex-wrap gap-1 border-b"
        >
            <Link
                v-for="(page, key) in pages"
                :key="key"
                :href="page.route({ query: { month: period.month } })"
                class="-mb-px border-b-2 px-3 py-2 text-sm font-semibold"
                :class="
                    key === current
                        ? 'border-primary text-primary'
                        : 'border-transparent text-muted-foreground hover:text-foreground'
                "
                :data-test="`gst-tab-${key}`"
            >
                {{ t(page.title) }}
            </Link>
        </nav>
    </header>
</template>
