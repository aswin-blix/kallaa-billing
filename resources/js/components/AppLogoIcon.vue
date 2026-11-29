<script setup lang="ts">
import type { HTMLAttributes } from 'vue';

defineOptions({
    inheritAttrs: false,
});

type Props = {
    className?: HTMLAttributes['class'];
};

defineProps<Props>();
</script>

<!-- Kallaa mark: the shop's cash drawer (கல்லா) with a coin dropping in. -->
<template>
    <svg
        xmlns="http://www.w3.org/2000/svg"
        viewBox="0 0 32 32"
        fill="none"
        :class="className"
        v-bind="$attrs"
        aria-hidden="true"
    >
        <circle cx="16" cy="6.5" r="3.5" fill="currentColor" opacity="0.9" />
        <path
            d="M4 13.5h24a1.5 1.5 0 0 1 1.5 1.5v10a3 3 0 0 1-3 3h-21a3 3 0 0 1-3-3V15A1.5 1.5 0 0 1 4 13.5Z"
            stroke="currentColor"
            stroke-width="2.2"
            stroke-linejoin="round"
        />
        <path
            d="M11 13.5h10"
            stroke="currentColor"
            stroke-width="3.2"
            stroke-linecap="round"
        />
        <path
            d="M12.5 21.5h7"
            stroke="currentColor"
            stroke-width="2.4"
            stroke-linecap="round"
        />
    </svg>
</template>
