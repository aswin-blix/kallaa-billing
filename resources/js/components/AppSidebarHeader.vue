<script setup lang="ts">
import { Search } from '@lucide/vue';
import { computed, ref } from 'vue';
import Breadcrumbs from '@/components/Breadcrumbs.vue';
import CommandPalette from '@/components/CommandPalette.vue';
import { SidebarTrigger } from '@/components/ui/sidebar';
import { useTrans } from '@/composables/useTrans';
import type { BreadcrumbItem } from '@/types';

withDefaults(
    defineProps<{
        breadcrumbs?: BreadcrumbItem[];
    }>(),
    {
        breadcrumbs: () => [],
    },
);

const { t, locale, setLocale } = useTrans();
const paletteOpen = ref(false);
const isMac =
    typeof navigator !== 'undefined' &&
    /Mac|iPhone|iPad/.test(navigator.platform);

const today = computed(() =>
    new Intl.DateTimeFormat(locale.value === 'ta' ? 'ta-IN' : 'en-IN', {
        weekday: 'short',
        day: 'numeric',
        month: 'short',
    }).format(new Date()),
);
</script>

<template>
    <header
        class="flex h-16 shrink-0 items-center gap-2 border-b border-sidebar-border/70 px-4 transition-[width,height] ease-linear group-has-data-[collapsible=icon]/sidebar-wrapper:h-12 md:px-4"
    >
        <div class="flex min-w-0 items-center gap-2">
            <SidebarTrigger class="-ml-1" />
            <template v-if="breadcrumbs && breadcrumbs.length > 0">
                <Breadcrumbs :breadcrumbs="breadcrumbs" />
            </template>
        </div>

        <div class="ml-auto flex items-center gap-2">
            <button
                type="button"
                class="flex h-9 items-center gap-2 rounded-lg border bg-card px-3 text-sm text-muted-foreground shadow-xs transition hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                data-test="open-search"
                @click="paletteOpen = true"
            >
                <Search class="size-4" />
                <span class="hidden sm:inline">{{ t('Search') }}</span>
                <kbd
                    class="hidden rounded border bg-muted px-1.5 font-mono text-[11px] sm:inline"
                    >{{ isMac ? '⌘' : 'Ctrl' }} K</kbd
                >
            </button>

            <div
                class="flex h-9 items-center rounded-lg border bg-card p-0.5 text-sm shadow-xs"
                role="group"
                :aria-label="t('Language')"
            >
                <button
                    type="button"
                    class="h-full rounded-md px-2.5 font-semibold transition"
                    :class="
                        locale === 'en'
                            ? 'bg-primary text-primary-foreground'
                            : 'text-muted-foreground hover:text-foreground'
                    "
                    :aria-pressed="locale === 'en'"
                    @click="setLocale('en')"
                >
                    EN
                </button>
                <button
                    type="button"
                    class="h-full rounded-md px-2.5 font-semibold transition"
                    :class="
                        locale === 'ta'
                            ? 'bg-primary text-primary-foreground'
                            : 'text-muted-foreground hover:text-foreground'
                    "
                    :aria-pressed="locale === 'ta'"
                    lang="ta"
                    @click="setLocale('ta')"
                >
                    த
                </button>
            </div>

            <span class="hidden text-sm text-muted-foreground lg:inline">{{
                today
            }}</span>
        </div>

        <CommandPalette v-model:open="paletteOpen" />
    </header>
</template>
