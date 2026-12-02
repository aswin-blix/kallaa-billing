<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { ShieldCheck, ShieldAlert } from '@lucide/vue';
import { computed } from 'vue';
import AppLogo from '@/components/AppLogo.vue';
import NavMain from '@/components/NavMain.vue';
import NavUser from '@/components/NavUser.vue';
import StoreSwitcher from '@/components/StoreSwitcher.vue';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { useTrans } from '@/composables/useTrans';
import { visibleNavigation } from '@/lib/navigation';
import { dashboard } from '@/routes';

const page = usePage();
const { t } = useTrans();
const licence = computed(() => page.props.tenant?.licence ?? null);
const navigation = computed(() =>
    visibleNavigation(
        page.props.auth.permissions ?? [],
        !!page.props.auth.user?.is_platform_admin,
        page.props.tenant?.business.features ?? null,
    ),
);
const licenceOk = computed(
    () =>
        !!licence.value &&
        licence.value.status === 'active' &&
        licence.value.daysLeft >= 0,
);
</script>

<template>
    <Sidebar collapsible="icon" variant="inset">
        <SidebarHeader class="gap-3">
            <SidebarMenu>
                <SidebarMenuItem>
                    <SidebarMenuButton size="lg" as-child>
                        <Link :href="dashboard()">
                            <AppLogo />
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
            <StoreSwitcher />
        </SidebarHeader>

        <SidebarContent>
            <NavMain :groups="navigation" />
        </SidebarContent>

        <SidebarFooter>
            <SidebarMenu v-if="licence">
                <SidebarMenuItem>
                    <SidebarMenuButton
                        class="cursor-default text-xs hover:bg-transparent"
                        :tooltip="
                            t(':days days left', { days: licence.daysLeft })
                        "
                    >
                        <component
                            :is="licenceOk ? ShieldCheck : ShieldAlert"
                            :class="
                                licenceOk ? 'text-emerald-300' : 'text-red-300'
                            "
                        />
                        <span
                            >{{
                                t(
                                    licenceOk
                                        ? 'Licence active'
                                        : 'Licence expired',
                                )
                            }}
                            ·
                            {{
                                t(':days days left', {
                                    days: Math.max(licence.daysLeft, 0),
                                })
                            }}</span
                        >
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
            <NavUser />
        </SidebarFooter>
    </Sidebar>
    <slot />
</template>
