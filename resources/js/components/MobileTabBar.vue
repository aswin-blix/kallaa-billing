<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import type { InertiaLinkProps } from '@inertiajs/vue3';
import {
    ChartColumn,
    LayoutDashboard,
    Menu,
    ReceiptText,
    ShoppingCart,
} from '@lucide/vue';
import type { Component } from 'vue';
import { useSidebar } from '@/components/ui/sidebar';
import { useCurrentUrl } from '@/composables/useCurrentUrl';
import { useTrans } from '@/composables/useTrans';
import { dashboard } from '@/routes';
import { create as billingCreate } from '@/routes/billing';
import { index as reportsIndex } from '@/routes/reports';
import { index as salesIndex } from '@/routes/sales';

/** Bottom tabs on phones; "More" opens the full menu. */
const { t } = useTrans();
const { isCurrentUrl } = useCurrentUrl();
const { setOpenMobile } = useSidebar();
const canSeeReports = (
    usePage().props.auth.permissions as string[] | undefined
)?.includes('reports.view');

type Tab = {
    title: string;
    icon: Component;
    href: NonNullable<InertiaLinkProps['href']> | null;
};

const tabs: Tab[] = [
    { title: 'Home', icon: LayoutDashboard, href: dashboard() },
    { title: 'New bill', icon: ShoppingCart, href: billingCreate() },
    { title: 'Bills', icon: ReceiptText, href: salesIndex() },
    {
        title: 'Reports',
        icon: ChartColumn,
        href: canSeeReports ? reportsIndex() : null,
    },
];
</script>

<template>
    <nav
        class="fixed inset-x-0 bottom-0 z-30 border-t bg-card/95 backdrop-blur md:hidden"
        :style="{ paddingBottom: 'env(safe-area-inset-bottom, 0px)' }"
        aria-label="Primary"
    >
        <ul class="grid grid-cols-5">
            <li v-for="tab in tabs" :key="tab.title">
                <Link
                    v-if="tab.href"
                    :href="tab.href"
                    class="flex flex-col items-center gap-0.5 py-2 text-[11px] font-semibold"
                    :class="
                        isCurrentUrl(tab.href)
                            ? 'text-primary'
                            : 'text-muted-foreground'
                    "
                >
                    <component :is="tab.icon" class="size-5" />
                    {{ t(tab.title) }}
                </Link>
                <span
                    v-else
                    class="flex flex-col items-center gap-0.5 py-2 text-[11px] font-semibold text-muted-foreground/50"
                    :title="t('Soon')"
                >
                    <component :is="tab.icon" class="size-5" />
                    {{ t(tab.title) }}
                </span>
            </li>
            <li>
                <button
                    type="button"
                    class="flex w-full flex-col items-center gap-0.5 py-2 text-[11px] font-semibold text-muted-foreground"
                    @click="setOpenMobile(true)"
                >
                    <Menu class="size-5" />
                    {{ t('More') }}
                </button>
            </li>
        </ul>
    </nav>
</template>
