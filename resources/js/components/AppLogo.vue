<script setup lang="ts">
import AppLogoIcon from '@/components/AppLogoIcon.vue';
</script>

<template>
    <div
        class="flex aspect-square size-8 items-center justify-center rounded-lg bg-sidebar-primary text-sidebar-primary-foreground"
    >
        <AppLogoIcon class="size-5" />
    </div>
    <div class="ml-1 grid flex-1 text-left leading-tight">
        <span class="truncate text-[15px] font-extrabold tracking-tight"
            >Kallaa <span class="font-semibold opacity-80">Billing</span></span
        >
        <span class="truncate text-[11px] opacity-70">கல்லா</span>
    </div>
</template>
