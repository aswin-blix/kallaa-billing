/**
 * Exact decimal arithmetic for bill and purchase maths, done the way the server's bcmath does it,
 * so the screen (and an offline receipt) shows the same paise as the saved bill.
 *
 * A value is a bigint holding the number × 10^8 (8 decimal places, like bcmath's scale 8):
 *  - dec(v, p) reads an input and rounds it to p places, like StockLedger::dec()
 *  - mul / div truncate to 8 places, like bcmul / bcdiv with scale 8
 *  - round(v, p) rounds half away from zero, like bcround()
 * Binary floating point (1.005 × 100 = 100.49999…) is never used for money.
 */
export type Dec = bigint;

const SCALE = 8;

/** Prices (rate, MRP, selling price) are kept to 6 decimals per stock unit, like App\Support\Money\Price. */
export const PRICE_PLACES = 6;
const ONE = 10n ** BigInt(SCALE);
const pow10 = (n: number): bigint => 10n ** BigInt(n);

/** A JavaScript number as plain decimal text (no exponent). */
function numberText(n: number): string {
    if (!Number.isFinite(n)) return '0';
    const text = String(n);
    return /e/i.test(text) ? n.toFixed(20).replace(/\.?0+$/, '') : text;
}

/** Round a non-negative integer held at `from` decimal places to `to` places, half up. */
function rescale(value: bigint, from: number, to: number): bigint {
    if (from <= to) return value * pow10(to - from);
    const divisor = pow10(from - to);
    const quotient = value / divisor;
    return (value % divisor) * 2n >= divisor ? quotient + 1n : quotient;
}

/** Read an input (text or number) rounded to `places` decimals; anything unreadable is 0. */
export function dec(value: unknown, places: number): Dec {
    const text =
        typeof value === 'number'
            ? numberText(value)
            : typeof value === 'string'
              ? value.trim()
              : '';
    const match = /^([+-]?)(\d*)(?:\.(\d*))?$/.exec(text);
    if (!match || (match[2] === '' && (match[3] ?? '') === '')) return 0n;
    const fraction = match[3] ?? '';
    const digits = BigInt((match[2] || '0') + fraction);
    const scaled =
        rescale(digits, fraction.length, places) * pow10(SCALE - places);
    return match[1] === '-' ? -scaled : scaled;
}

/** A price read from input, to 6 decimals (Price::of). */
export const price = (value: unknown): Dec => dec(value, PRICE_PLACES);

export const add = (a: Dec, b: Dec): Dec => a + b;
export const sub = (a: Dec, b: Dec): Dec => a - b;
/** a × b, truncated to 8 places (bcmul scale 8). */
export const mul = (a: Dec, b: Dec): Dec => (a * b) / ONE;
/** a ÷ b, truncated to 8 places (bcdiv scale 8); 0 when b is 0. */
export const div = (a: Dec, b: Dec): Dec => (b === 0n ? 0n : (a * ONE) / b);
export const sum = (values: Dec[]): Dec => values.reduce((a, b) => a + b, 0n);

/** Round half away from zero to `places` decimals (bcround). */
export function round(value: Dec, places = 2): Dec {
    const negative = value < 0n;
    const absolute = negative ? -value : value;
    const rounded = rescale(absolute, SCALE, places) * pow10(SCALE - places);
    return negative ? -rounded : rounded;
}

export const min = (a: Dec, b: Dec): Dec => (a < b ? a : b);
export const max = (a: Dec, b: Dec): Dec => (a > b ? a : b);

/** The value as a JavaScript number, for display. */
export function toNumber(value: Dec): number {
    const negative = value < 0n;
    const absolute = negative ? -value : value;
    const whole = absolute / ONE;
    const fraction = String(absolute % ONE).padStart(SCALE, '0');
    return Number(`${negative ? '-' : ''}${whole}.${fraction}`);
}

/** The value as fixed text with `places` decimals (rounded half away from zero), like bcmath's output. */
export function toText(value: Dec, places = 2): string {
    const rounded = round(value, places);
    const negative = rounded < 0n;
    const absolute = (negative ? -rounded : rounded) / pow10(SCALE - places);
    const digits = String(absolute).padStart(places + 1, '0');
    const whole = places > 0 ? digits.slice(0, -places) : digits;
    const fraction = places > 0 ? `.${digits.slice(-places)}` : '';
    return `${negative ? '-' : ''}${whole}${fraction}`;
}

/** A price as people read it, like Price::show: at least 2 decimals, more only when it has them ("50.00", "3.333333"). */
export function priceText(value: Dec): string {
    const text = toText(value, PRICE_PLACES).replace(/0+$/, '');
    const [whole, fraction = ''] = text.split('.');
    return `${whole}.${fraction.padEnd(2, '0')}`;
}

/** Round a plain number half away from zero, without float surprises (1.005 → 1.01). */
export const roundNumber = (value: number, places = 2): number =>
    toNumber(round(dec(value, SCALE), places));

const CENT = 10n ** BigInt(SCALE - 2);

/**
 * Split an amount over lines by weight, to the paisa, exactly like App\Support\Money\Spread: each share
 * rounded, leftover paise one at a time to the biggest lines (first wins a tie); shares never cross
 * zero, a negative share is never below minus its weight, and with capAtWeight a share is never above it.
 */
export function spread(
    amount: Dec,
    weights: Dec[],
    capAtWeight = false,
): Dec[] {
    const total = sum(weights);
    if (amount === 0n || total <= 0n) return weights.map(() => 0n);

    const negative = amount < 0n;
    const shares = weights.map((w) => round(div(mul(amount, w), total), 2));
    const order = weights
        .map((w, i) => ({ w, i }))
        .sort((a, b) => (a.w === b.w ? a.i - b.i : a.w > b.w ? -1 : 1))
        .map((x) => x.i);

    let left = amount - sum(shares);
    const step = left > 0n ? CENT : -CENT;
    for (let guard = 0; left !== 0n && guard < 100; guard++) {
        let moved = false;
        for (const i of order) {
            if (left === 0n) break;
            const next = shares[i] + step;
            const low = negative ? -weights[i] : 0n;
            const high = negative ? 0n : capAtWeight ? weights[i] : null;
            if (
                weights[i] <= 0n ||
                next < low ||
                (high !== null && next > high)
            )
                continue;
            shares[i] = next;
            left -= step;
            moved = true;
        }
        if (!moved) break;
    }
    return shares;
}
