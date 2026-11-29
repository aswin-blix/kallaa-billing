<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import { ShieldAlert } from '@lucide/vue';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import { useTrans } from '@/composables/useTrans';
import { dashboard } from '@/routes';

const page = usePage();
const { t } = useTrans();
const store = computed(() => page.props.tenant?.currentStore);
</script>

<template>
    <Head :title="t('Licence not active')" />
    <div
        class="mx-auto flex w-full max-w-lg flex-col items-center gap-4 p-8 text-center"
    >
        <ShieldAlert class="size-12 text-destructive" />
        <h1 class="text-2xl font-extrabold">{{ t('Licence not active') }}</h1>
        <p class="text-muted-foreground">
            {{
                t(
                    'Billing and stock for :store are paused because its licence has expired or been suspended. Your data is safe. Ask the owner to renew the licence.',
                    { store: store?.name ?? '' },
                )
            }}
        </p>
        <Button as-child variant="outline"
            ><Link :href="dashboard()">{{
                t('Back to dashboard')
            }}</Link></Button
        >
    </div>
</template>
