<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import {
    SidebarGroup,
    SidebarGroupLabel,
    SidebarMenu,
    SidebarMenuBadge,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { useCurrentUrl } from '@/composables/useCurrentUrl';
import { useTrans } from '@/composables/useTrans';
import type { AppNavGroup } from '@/lib/navigation';

defineProps<{
    groups: AppNavGroup[];
}>();

const { isCurrentUrl } = useCurrentUrl();
const { t } = useTrans();
</script>

<template>
    <SidebarGroup v-for="group in groups" :key="group.title" class="py-1">
        <SidebarGroupLabel class="text-sidebar-foreground/60">{{
            t(group.title)
        }}</SidebarGroupLabel>
        <SidebarMenu>
            <SidebarMenuItem v-for="item in group.items" :key="item.title">
                <SidebarMenuButton
                    v-if="item.href"
                    as-child
                    :is-active="isCurrentUrl(item.href)"
                    :tooltip="t(item.title)"
                >
                    <Link :href="item.href">
                        <component :is="item.icon" />
                        <span>{{ t(item.title) }}</span>
                    </Link>
                </SidebarMenuButton>
                <template v-else>
                    <SidebarMenuButton
                        aria-disabled="true"
                        class="cursor-default opacity-55 hover:bg-transparent hover:text-sidebar-foreground"
                        :tooltip="`${t(item.title)} · ${t('Soon')}`"
                    >
                        <component :is="item.icon" />
                        <span>{{ t(item.title) }}</span>
                    </SidebarMenuButton>
                    <SidebarMenuBadge
                        class="rounded-full bg-sidebar-accent px-1.5 text-[10px] font-semibold tracking-wide text-sidebar-foreground/70 uppercase"
                        >{{ t('Soon') }}</SidebarMenuBadge
                    >
                </template>
            </SidebarMenuItem>
        </SidebarMenu>
    </SidebarGroup>
</template>
