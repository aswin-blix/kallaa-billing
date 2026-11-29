<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { Button } from '@/components/ui/button';
import { useTrans } from '@/composables/useTrans';

defineProps<{
    links: { url: string | null; label: string; active: boolean }[];
    lastPage: number;
}>();

const { t } = useTrans();
</script>

<template>
    <nav
        v-if="lastPage > 1"
        class="flex flex-wrap justify-center gap-1"
        :aria-label="t('Pages')"
    >
        <Button
            v-for="link in links"
            :key="link.label"
            size="sm"
            :variant="link.active ? 'default' : 'outline'"
            :disabled="!link.url"
            @click="
                link.url &&
                router.get(
                    link.url,
                    {},
                    { preserveScroll: true, preserveState: true },
                )
            "
            ><span v-html="link.label"
        /></Button>
    </nav>
</template>
