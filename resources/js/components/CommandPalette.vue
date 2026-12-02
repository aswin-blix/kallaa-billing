<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { CornerDownLeft, Search, Store } from '@lucide/vue';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    watch,
} from 'vue';
import type { Component } from 'vue';
import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { useTrans } from '@/composables/useTrans';
import { visibleNavigation } from '@/lib/navigation';
import { switchMethod } from '@/routes/stores';

/** Ctrl+K / ⌘K: jump to any screen or switch store from the keyboard. */
const open = defineModel<boolean>('open', { default: false });

const page = usePage();
const { t, locale } = useTrans();
const query = ref('');
const active = ref(0);
const input = ref<HTMLInputElement | null>(null);

type Entry = {
    key: string;
    label: string;
    hint: string;
    icon: Component;
    soon: boolean;
    search: string;
    run: () => void;
};

const entries = computed<Entry[]>(() => {
    const pages: Entry[] = visibleNavigation(
        page.props.auth.permissions ?? [],
        !!page.props.auth.user?.is_platform_admin,
        page.props.tenant?.business.features ?? null,
    ).flatMap((group) =>
        group.items.map((item) => ({
            key: `page:${item.title}`,
            label: t(item.title),
            hint: item.href ? t(group.title) : t('Soon'),
            icon: item.icon,
            soon: !item.href,
            search: `${item.title} ${t(item.title)} ${group.title} ${item.keywords ?? ''}`.toLowerCase(),
            run: () => {
                if (item.href) {
                    router.visit(item.href);
                }
            },
        })),
    );

    const tenant = page.props.tenant;
    const stores: Entry[] =
        tenant && tenant.stores.length > 1
            ? tenant.stores.map((store) => ({
                  key: `store:${store.id}`,
                  label:
                      locale.value === 'ta' && store.name_ta
                          ? store.name_ta
                          : store.name,
                  hint:
                      store.id === tenant.currentStore?.id
                          ? t('Current')
                          : t('Switch to store'),
                  icon: Store,
                  soon: false,
                  search: `${store.name} ${store.name_ta ?? ''} ${store.city ?? ''} store`.toLowerCase(),
                  run: () => router.post(switchMethod(store.id)),
              }))
            : [];

    return [...pages, ...stores];
});

const results = computed(() => {
    const words = query.value.toLowerCase().trim().split(/\s+/).filter(Boolean);

    return entries.value.filter((entry) =>
        words.every((word) => entry.search.includes(word)),
    );
});

watch(query, () => (active.value = 0));

watch(open, async (isOpen) => {
    if (isOpen) {
        query.value = '';
        active.value = 0;
        await nextTick();
        input.value?.focus();
    }
});

function choose(entry: Entry | undefined): void {
    if (!entry || entry.soon) {
        return;
    }

    open.value = false;
    entry.run();
}

function onKeydown(event: KeyboardEvent): void {
    if (event.key === 'ArrowDown') {
        event.preventDefault();
        active.value = Math.min(active.value + 1, results.value.length - 1);
    } else if (event.key === 'ArrowUp') {
        event.preventDefault();
        active.value = Math.max(active.value - 1, 0);
    } else if (event.key === 'Enter') {
        event.preventDefault();
        choose(results.value[active.value]);
    }
}

function onGlobalKeydown(event: KeyboardEvent): void {
    if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k') {
        event.preventDefault();
        open.value = !open.value;
    }
}

onMounted(() => window.addEventListener('keydown', onGlobalKeydown));
onBeforeUnmount(() => window.removeEventListener('keydown', onGlobalKeydown));
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="gap-0 overflow-hidden p-0 sm:max-w-lg">
            <DialogTitle class="sr-only">{{ t('Search') }}</DialogTitle>
            <div class="flex items-center gap-2 border-b px-4">
                <Search class="size-4 shrink-0 text-muted-foreground" />
                <input
                    id="command-search"
                    ref="input"
                    v-model="query"
                    type="text"
                    autocomplete="off"
                    :placeholder="t('Search pages and stores…')"
                    class="h-12 w-full bg-transparent text-sm outline-none placeholder:text-muted-foreground"
                    @keydown="onKeydown"
                />
            </div>
            <ul class="max-h-80 overflow-y-auto p-2" role="listbox">
                <li
                    v-for="(entry, index) in results"
                    :key="entry.key"
                    role="option"
                    :aria-selected="index === active"
                    :aria-disabled="entry.soon"
                    class="flex cursor-pointer items-center gap-3 rounded-md px-3 py-2 text-sm"
                    :class="[
                        index === active
                            ? 'bg-accent text-accent-foreground'
                            : '',
                        entry.soon ? 'cursor-default opacity-50' : '',
                    ]"
                    @mouseenter="active = index"
                    @click="choose(entry)"
                >
                    <component
                        :is="entry.icon"
                        class="size-4 text-muted-foreground"
                    />
                    <span class="flex-1 truncate">{{ entry.label }}</span>
                    <span class="text-xs text-muted-foreground">{{
                        entry.hint
                    }}</span>
                    <CornerDownLeft
                        v-if="index === active && !entry.soon"
                        class="size-3.5 text-muted-foreground"
                    />
                </li>
                <li
                    v-if="results.length === 0"
                    class="px-3 py-6 text-center text-sm text-muted-foreground"
                >
                    {{ t('No matches. Try another word.') }}
                </li>
            </ul>
        </DialogContent>
    </Dialog>
</template>
