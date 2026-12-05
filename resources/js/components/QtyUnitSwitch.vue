<script setup lang="ts">
import { useTrans } from '@/composables/useTrans';
import type { QtyUnit } from '@/lib/packs';

/**
 * "strip / pcs": whether a line's quantity is typed in the item's pack or in stock units
 * (decision #111). Shown only for an item that has a pack.
 */
const props = withDefaults(
    defineProps<{
        packUnit: string | null | undefined;
        unit: string | null | undefined;
        /** Used for the buttons' test ids: `${id}-pack`, `${id}-base`. */
        id: string | number;
        disabled?: boolean;
        align?: 'center' | 'end';
    }>(),
    { disabled: false, align: 'end' },
);
const model = defineModel<QtyUnit | undefined>({ required: true });
const { t } = useTrans();
const units = ['pack', 'base'] as const;
</script>

<template>
    <div
        class="mt-1 flex gap-1 text-xs"
        :class="props.align === 'center' ? 'justify-center' : 'justify-end'"
        role="group"
        :aria-label="t('Count in')"
    >
        <button
            v-for="u in units"
            :key="u"
            type="button"
            class="rounded-full border px-2 py-0.5 disabled:opacity-60"
            :class="
                (model ?? 'base') === u
                    ? 'border-primary bg-primary text-primary-foreground'
                    : 'text-muted-foreground'
            "
            :aria-pressed="(model ?? 'base') === u"
            :data-unit="`${props.id}-${u}`"
            :disabled="props.disabled"
            @click="model = u"
        >
            {{ u === 'pack' ? props.packUnit : props.unit }}
        </button>
    </div>
</template>
