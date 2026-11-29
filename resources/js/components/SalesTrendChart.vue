<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useTrans } from '@/composables/useTrans';
import { formatMoney } from '@/lib/format';

/** Daily sales as thin bars, one hue, with a hover tooltip and a hidden table for screen readers. */
const props = defineProps<{
    days: { date: string; sales: string; bills: number }[];
}>();

const { t, locale } = useTrans();

// Drawn at the card's real width, so labels stay 11px on phones and desktops alike.
const root = ref<HTMLElement | null>(null);
const width = ref(640);
let observer: ResizeObserver | undefined;
onMounted(() => {
    if (!root.value) return;
    width.value = Math.max(root.value.clientWidth, 280);
    observer = new ResizeObserver(([entry]) => {
        if (entry) width.value = Math.max(entry.contentRect.width, 280);
    });
    observer.observe(root.value);
});
onBeforeUnmount(() => observer?.disconnect());

const height = 200;
const pad = { top: 12, right: 8, bottom: 26, left: 52 };
const plotW = computed(() => width.value - pad.left - pad.right);
const plotH = height - pad.top - pad.bottom;

const max = computed(() => {
    const top = Math.max(...props.days.map((d) => Number(d.sales)), 0);
    if (top <= 0) return 1000;
    // Round the axis up to a tidy number (1, 2 or 5 × 10ⁿ).
    const step = 10 ** Math.floor(Math.log10(top));
    const nice = [1, 2, 5, 10].map((m) => m * step).find((v) => v >= top);
    return nice ?? top;
});
const ticks = computed(() => [0, max.value / 2, max.value]);

const slot = computed(() => plotW.value / Math.max(props.days.length, 1));
// Date labels need about 52px each; today is always labelled.
const labelEvery = computed(() => Math.max(1, Math.ceil(52 / slot.value)));
const barW = computed(() => Math.max(Math.min(slot.value - 6, 28), 4));

function bar(i: number): { x: number; y: number; h: number } {
    const value = Number(props.days[i]?.sales ?? 0);
    const h = (value / max.value) * plotH;
    return {
        x: pad.left + i * slot.value + (slot.value - barW.value) / 2,
        y: pad.top + plotH - h,
        h,
    };
}

/** Bar with 4px rounded top corners, flat on the baseline. */
function path(i: number): string {
    const { x, y, h } = bar(i);
    if (h <= 0) return '';
    const w = barW.value;
    const r = Math.min(4, w / 2, h);
    return `M${x},${y + h} V${y + r} Q${x},${y} ${x + r},${y} H${x + w - r} Q${x + w},${y} ${x + w},${y + r} V${y + h} Z`;
}

const short = (v: number) =>
    v >= 100000
        ? `${(v / 100000).toFixed(v % 100000 ? 1 : 0)}L`
        : v >= 1000
          ? `${(v / 1000).toFixed(v % 1000 ? 1 : 0)}k`
          : String(Math.round(v));

const dayLabel = (iso: string) =>
    new Intl.DateTimeFormat(locale.value === 'ta' ? 'ta-IN' : 'en-IN', {
        day: 'numeric',
        month: 'short',
    }).format(new Date(`${iso}T00:00:00`));

const hover = ref<number | null>(null);
const tip = computed(() => {
    if (hover.value === null) return null;
    const d = props.days[hover.value];
    if (!d) return null;
    const { x } = bar(hover.value);
    return {
        // Keep the tooltip inside the card at both ends.
        left: Math.min(
            Math.max(((x + barW.value / 2) / width.value) * 100, 12),
            88,
        ),
        date: dayLabel(d.date),
        sales: formatMoney(d.sales, locale.value),
        bills: d.bills,
    };
});
</script>

<template>
    <div ref="root" class="relative" @mouseleave="hover = null">
        <svg
            :viewBox="`0 0 ${width} ${height}`"
            class="h-auto w-full"
            role="img"
            :aria-label="t('Sales for the last 14 days')"
        >
            <g class="text-muted-foreground">
                <template v-for="v in ticks" :key="v">
                    <line
                        :x1="pad.left"
                        :x2="width - pad.right"
                        :y1="pad.top + plotH - (v / max) * plotH"
                        :y2="pad.top + plotH - (v / max) * plotH"
                        stroke="currentColor"
                        :stroke-opacity="v === 0 ? 0.35 : 0.12"
                        stroke-width="1"
                    />
                    <text
                        :x="pad.left - 8"
                        :y="pad.top + plotH - (v / max) * plotH + 4"
                        text-anchor="end"
                        class="fill-current text-[11px] tabular-nums"
                    >
                        ₹{{ short(v) }}
                    </text>
                </template>
                <template v-for="(d, i) in days" :key="d.date">
                    <text
                        v-if="(days.length - 1 - i) % labelEvery === 0"
                        :x="bar(i).x + barW / 2"
                        :y="height - 8"
                        text-anchor="middle"
                        class="fill-current text-[11px]"
                    >
                        {{ dayLabel(d.date) }}
                    </text>
                </template>
            </g>
            <g>
                <path
                    v-for="(d, i) in days"
                    :key="d.date"
                    :d="path(i)"
                    class="fill-primary transition-opacity"
                    :class="hover !== null && hover !== i ? 'opacity-45' : ''"
                />
            </g>
            <!-- Hit areas wider than the bars. -->
            <rect
                v-for="(d, i) in days"
                :key="`hit-${d.date}`"
                :x="pad.left + i * slot"
                :y="pad.top"
                :width="slot"
                :height="plotH"
                fill="transparent"
                @mouseenter="hover = i"
                @focus="hover = i"
            />
        </svg>
        <div
            v-if="tip"
            class="pointer-events-none absolute top-0 z-10 -translate-x-1/2 rounded-lg border bg-popover px-3 py-2 text-xs shadow-md"
            :style="{ left: `${tip.left}%` }"
        >
            <p class="font-semibold">{{ tip.date }}</p>
            <p class="tabular-nums">{{ tip.sales }}</p>
            <p class="text-muted-foreground">
                {{ t(':count bills', { count: tip.bills }) }}
            </p>
        </div>
        <table class="sr-only">
            <caption>
                {{ t('Sales for the last 14 days') }}
            </caption>
            <tbody>
                <tr v-for="d in days" :key="d.date">
                    <th scope="row">{{ dayLabel(d.date) }}</th>
                    <td>{{ formatMoney(d.sales, locale) }}</td>
                    <td>{{ t(':count bills', { count: d.bills }) }}</td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
