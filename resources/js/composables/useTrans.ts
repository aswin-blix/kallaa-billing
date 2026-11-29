import { router, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { update as updateLocale } from '@/routes/locale';

/**
 * English is the source text; Tamil comes from lang/ta.json, shared by the
 * server for the current locale. Missing keys fall back to English.
 */
export function useTrans() {
    const page = usePage();

    const locale = computed(() => page.props.locale ?? 'en');

    function t(
        key: string,
        replace: Record<string, string | number> = {},
    ): string {
        let text = page.props.translations?.[key] ?? key;

        for (const [name, value] of Object.entries(replace)) {
            text = text.replaceAll(`:${name}`, String(value));
        }

        return text;
    }

    function setLocale(next: 'en' | 'ta'): void {
        if (next === locale.value) {
            return;
        }

        router.post(
            updateLocale(),
            { locale: next },
            { preserveScroll: true, preserveState: true },
        );
    }

    return { t, locale, setLocale };
}
