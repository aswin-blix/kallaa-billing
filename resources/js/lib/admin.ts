/** Licence badge text (translation key + values) and colour for the admin pages. */
export function licenceBadge(
    daysLeft: number | null,
    status: string | null,
): { label: string; values: Record<string, number>; tone: string } {
    if (status === 'suspended') {
        return {
            label: 'Suspended',
            values: {},
            tone: 'bg-destructive/10 text-destructive',
        };
    }
    if (daysLeft === null) {
        return {
            label: 'No licence',
            values: {},
            tone: 'bg-muted text-muted-foreground',
        };
    }
    if (daysLeft < 0) {
        return {
            label: 'Expired :days days ago',
            values: { days: -daysLeft },
            tone: 'bg-destructive/10 text-destructive',
        };
    }
    if (daysLeft <= 14) {
        return {
            label: ':days days left',
            values: { days: daysLeft },
            tone: 'bg-amber-100 text-amber-900 dark:bg-amber-500/15 dark:text-amber-300',
        };
    }
    return {
        label: ':days days left',
        values: { days: daysLeft },
        tone: 'bg-primary/10 text-primary',
    };
}

/** Days from today (local) to an ISO date; negative when past. */
export function daysUntil(isoDate: string | null): number | null {
    if (!isoDate) return null;
    const today = new Date();
    today.setHours(0, 0, 0, 0);
    const date = new Date(`${isoDate.slice(0, 10)}T00:00:00`);
    return Math.round((date.getTime() - today.getTime()) / 86_400_000);
}

/** Store fields shared by the create-account and add-store forms. */
export type StoreFields = {
    name: string;
    name_ta: string;
    login_code: string;
    invoice_prefix: string;
    gstin: string;
    address: string;
    city: string;
    state: string;
    state_code: string;
    pincode: string;
    phone: string;
};

export function emptyStore(): StoreFields {
    return {
        name: '',
        name_ta: '',
        login_code: '',
        invoice_prefix: '',
        gstin: '',
        address: '',
        city: '',
        state: 'Tamil Nadu',
        state_code: '33',
        pincode: '',
        phone: '',
    };
}

/** "Lakshmi Traders" → login code "LT1", prefix "LT" (the admin can change both). */
export function suggestCodes(name: string): { login: string; prefix: string } {
    const words = name
        .toUpperCase()
        .replace(/[^A-Z0-9 ]/g, '')
        .split(/\s+/)
        .filter(Boolean);
    const initials = words.map((w) => w[0]).join('');
    const base = (initials.length >= 2 ? initials : (words[0] ?? '')).slice(
        0,
        3,
    );
    return { login: base ? `${base}1` : '', prefix: base.slice(0, 3) };
}

/** A readable random password for a new owner (shown once to the admin). */
export function randomPassword(): string {
    const letters = 'abcdefghjkmnpqrstuvwxyz';
    const digits = '23456789';
    const pick = (set: string, n: number) =>
        Array.from(
            crypto.getRandomValues(new Uint32Array(n)),
            (v) => set[v % set.length],
        ).join('');
    return `${pick(letters, 4)}-${pick(digits, 4)}-${pick(letters, 4)}`;
}
