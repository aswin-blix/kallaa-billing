<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { Check, ChevronsUpDown, Store } from '@lucide/vue';
import { computed } from 'vue';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import {
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    useSidebar,
} from '@/components/ui/sidebar';
import { useTrans } from '@/composables/useTrans';
import { switchMethod } from '@/routes/stores';

const page = usePage();
const { t, locale } = useTrans();
const { isMobile } = useSidebar();

const tenant = computed(() => page.props.tenant);
const current = computed(() => tenant.value?.currentStore ?? null);
const stores = computed(() => tenant.value?.stores ?? []);

function storeName(store: { name: string; name_ta: string | null }): string {
    return locale.value === 'ta' && store.name_ta ? store.name_ta : store.name;
}

function switchTo(id: string): void {
    if (id !== current.value?.id) {
        router.post(switchMethod(id));
    }
}
</script>

<template>
    <SidebarMenu v-if="current">
        <SidebarMenuItem>
            <DropdownMenu v-if="stores.length > 1">
                <DropdownMenuTrigger as-child>
                    <SidebarMenuButton
                        size="lg"
                        class="bg-sidebar-accent/60 data-[state=open]:bg-sidebar-accent"
                        data-test="store-switcher"
                    >
                        <Store class="text-sidebar-primary" />
                        <div class="grid flex-1 text-left leading-tight">
                            <span class="truncate text-sm font-semibold">{{
                                storeName(current)
                            }}</span>
                            <span class="truncate text-xs opacity-70"
                                >{{ current.login_code
                                }}<template v-if="current.city">
                                    · {{ current.city }}</template
                                ></span
                            >
                        </div>
                        <ChevronsUpDown class="ml-auto size-4 opacity-70" />
                    </SidebarMenuButton>
                </DropdownMenuTrigger>
                <DropdownMenuContent
                    class="w-(--reka-dropdown-menu-trigger-width) min-w-60 rounded-lg"
                    :side="isMobile ? 'bottom' : 'right'"
                    align="start"
                    :side-offset="4"
                >
                    <DropdownMenuLabel class="text-xs text-muted-foreground">{{
                        t('Switch store')
                    }}</DropdownMenuLabel>
                    <DropdownMenuItem
                        v-for="store in stores"
                        :key="store.id"
                        class="gap-2"
                        @select="switchTo(store.id)"
                    >
                        <Store class="size-4 opacity-60" />
                        <div class="grid flex-1">
                            <span class="truncate">{{ storeName(store) }}</span>
                            <span class="text-xs text-muted-foreground">{{
                                store.login_code
                            }}</span>
                        </div>
                        <Check
                            v-if="store.id === current.id"
                            class="size-4 text-primary"
                        />
                    </DropdownMenuItem>
                    <DropdownMenuSeparator />
                    <DropdownMenuLabel
                        class="text-xs font-normal text-muted-foreground"
                        >{{
                            t('Owner view across :count stores', {
                                count: stores.length,
                            })
                        }}</DropdownMenuLabel
                    >
                </DropdownMenuContent>
            </DropdownMenu>

            <SidebarMenuButton
                v-else
                size="lg"
                class="cursor-default bg-sidebar-accent/60 hover:bg-sidebar-accent/60"
            >
                <Store class="text-sidebar-primary" />
                <div class="grid flex-1 text-left leading-tight">
                    <span class="truncate text-sm font-semibold">{{
                        storeName(current)
                    }}</span>
                    <span class="truncate text-xs opacity-70"
                        >{{ current.login_code
                        }}<template v-if="current.city">
                            · {{ current.city }}</template
                        ></span
                    >
                </div>
            </SidebarMenuButton>
        </SidebarMenuItem>
    </SidebarMenu>
</template>
