<script setup lang="ts">
import {
    Pill,
    PillBottle,
    Shapes,
    ShoppingBasket,
    Store,
    Truck,
    Wrench,
} from '@lucide/vue';
import type { Component } from 'vue';
import type { BusinessTypeOption } from '@/types/tenant';

/** Big tiles for "What kind of business is this?". Options come from BusinessType::options(). */
defineProps<{ options: BusinessTypeOption[]; name?: string }>();
const model = defineModel<string | null>({ required: true });

const icons: Record<string, Component> = {
    grocery: ShoppingBasket,
    retail: Store,
    wholesale: Truck,
    medical: Pill,
    medical_wholesale: PillBottle,
    services: Wrench,
    mixed: Shapes,
};
</script>

<template>
    <fieldset class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        <label
            v-for="o in options"
            :key="o.value"
            class="flex cursor-pointer gap-3 rounded-xl border p-4 transition-colors hover:bg-muted/50 has-checked:border-primary has-checked:bg-primary/5 has-focus-visible:ring-2 has-focus-visible:ring-ring"
            :data-test="`business-type-${o.value}`"
        >
            <input
                v-model="model"
                type="radio"
                :name="name ?? 'business_type'"
                :value="o.value"
                class="sr-only"
            />
            <span
                class="flex size-10 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-primary"
                aria-hidden="true"
            >
                <component :is="icons[o.value] ?? Store" class="size-5" />
            </span>
            <span class="grid gap-0.5">
                <span class="font-semibold">{{ o.label }}</span>
                <span class="text-xs text-muted-foreground">{{ o.hint }}</span>
            </span>
        </label>
    </fieldset>
</template>
