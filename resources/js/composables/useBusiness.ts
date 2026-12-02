import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import type { BusinessFeature } from '@/types/tenant';

/**
 * What this kind of business needs (App\Support\Business\BusinessType). Only decides what is shown:
 * a grocery shop sees weighing-scale fields, a salon doesn't see stock pages.
 */
export function useBusiness() {
    const page = usePage();
    const business = computed(() => page.props.tenant?.business ?? null);

    return {
        business,
        /** True when the account's kind of business uses this feature (or nothing is known yet). */
        has: (feature: BusinessFeature): boolean =>
            !business.value || business.value.features.includes(feature),
        /** What a new product starts as. */
        itemType: computed(() => business.value?.itemType ?? 'goods'),
    };
}
