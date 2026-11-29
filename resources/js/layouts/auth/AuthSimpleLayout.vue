<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import AppLogoIcon from '@/components/AppLogoIcon.vue';
import { useTrans } from '@/composables/useTrans';
import { home } from '@/routes';

defineProps<{
    title?: string;
    description?: string;
}>();

const { t, locale, setLocale } = useTrans();
</script>

<template>
    <div
        class="relative flex min-h-svh flex-col items-center justify-center gap-6 bg-background p-6 md:p-10"
    >
        <div
            class="absolute top-4 right-4 flex h-9 items-center rounded-lg border bg-card p-0.5 text-sm shadow-xs"
            role="group"
            aria-label="Language"
        >
            <button
                type="button"
                class="h-full rounded-md px-2.5 font-semibold"
                :class="
                    locale === 'en'
                        ? 'bg-primary text-primary-foreground'
                        : 'text-muted-foreground'
                "
                :aria-pressed="locale === 'en'"
                @click="setLocale('en')"
            >
                EN
            </button>
            <button
                type="button"
                class="h-full rounded-md px-2.5 font-semibold"
                :class="
                    locale === 'ta'
                        ? 'bg-primary text-primary-foreground'
                        : 'text-muted-foreground'
                "
                :aria-pressed="locale === 'ta'"
                lang="ta"
                @click="setLocale('ta')"
            >
                த
            </button>
        </div>
        <div class="w-full max-w-sm">
            <div class="flex flex-col gap-8">
                <div class="flex flex-col items-center gap-4">
                    <Link
                        :href="home()"
                        class="flex flex-col items-center gap-2 font-medium"
                    >
                        <div
                            class="mb-1 flex size-14 items-center justify-center rounded-2xl bg-primary text-primary-foreground shadow-sm"
                        >
                            <AppLogoIcon class="size-8" />
                        </div>
                        <span class="text-xl font-extrabold tracking-tight"
                            >Kallaa
                            <span class="font-semibold text-muted-foreground"
                                >Billing</span
                            ></span
                        >
                        <span class="text-xs text-muted-foreground"
                            >கல்லா · Billing · Stock · Accounts</span
                        >
                    </Link>
                    <div class="space-y-2 text-center">
                        <h1 class="text-lg font-bold">{{ t(title ?? '') }}</h1>
                        <p class="text-center text-sm text-muted-foreground">
                            {{ t(description ?? '') }}
                        </p>
                    </div>
                </div>
                <slot />
            </div>
        </div>
    </div>
</template>
