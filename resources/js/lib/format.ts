/** Indian number formatting: ₹1,23,456.50 */
export function formatMoney(
    value: string | number | null | undefined,
    locale: string = 'en',
    withSymbol = true,
): string {
    if (value === null || value === undefined || value === '') {
        return '—';
    }

    const number = typeof value === 'number' ? value : Number(value);

    if (Number.isNaN(number)) {
        return String(value);
    }

    return new Intl.NumberFormat(locale === 'ta' ? 'ta-IN' : 'en-IN', {
        style: withSymbol ? 'currency' : 'decimal',
        currency: 'INR',
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    }).format(number);
}

/** Quantity with the unit's decimal places: 1.250 kg, 12 pcs. */
export function formatQuantity(
    value: string | number | null | undefined,
    decimals = 0,
): string {
    if (value === null || value === undefined || value === '') {
        return '—';
    }

    return new Intl.NumberFormat('en-IN', {
        minimumFractionDigits: decimals,
        maximumFractionDigits: decimals,
    }).format(Number(value));
}

/** "18.00" -> "18%", "0.25" -> "0.25%" */
export function formatPercent(
    value: string | number | null | undefined,
): string {
    if (value === null || value === undefined || value === '') {
        return '—';
    }

    return `${Number(value)}%`;
}

/** Shops are in India: dates are always shown in IST (App\\Support\\BusinessTime::ZONE). */
export const BUSINESS_TIME_ZONE = 'Asia/Kolkata';

/** "2026-11-29" or ISO timestamp -> "29 Nov 2026" (Asia/Kolkata). */
export function formatDate(
    value: string | null | undefined,
    locale: string = 'en',
): string {
    if (!value) {
        return '—';
    }

    const date = /^\d{4}-\d{2}-\d{2}$/.test(value)
        ? new Date(`${value}T00:00:00+05:30`)
        : new Date(value);

    return new Intl.DateTimeFormat(locale === 'ta' ? 'ta-IN' : 'en-IN', {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        timeZone: BUSINESS_TIME_ZONE,
    }).format(date);
}

/** ISO timestamp -> "29 Nov 2026, 4:05 pm" (Asia/Kolkata). */
export function formatDateTime(
    value: string | null | undefined,
    locale: string = 'en',
): string {
    if (!value) {
        return '—';
    }

    return new Intl.DateTimeFormat(locale === 'ta' ? 'ta-IN' : 'en-IN', {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        hour: 'numeric',
        minute: '2-digit',
        timeZone: BUSINESS_TIME_ZONE,
    }).format(new Date(value));
}
