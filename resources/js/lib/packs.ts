/**
 * Quantities typed in a product's pack (strips) and counted in stock units (tablets), decision #111.
 * The same steps as App\Support\Stock\PackQty: a line typed in packs is multiplied by the pack size;
 * the server keeps it in stock units with the pack size as the line's unit_factor.
 */
import { dec, mul, toText } from './decimal';

export type QtyUnit = 'pack' | 'base';

/** Plain text of a decimal: "150.000" → "150", "22.500" → "22.5". */
export const trimmed = (text: string): string =>
    text.includes('.') ? text.replace(/\.?0+$/, '') : text;

/** The pack size a line typed in `unit` counts by, or null when it is typed in stock units. */
export function factorOf(
    unit: QtyUnit | undefined,
    packSize: string | null | undefined,
): string | null {
    return unit === 'pack' && packSize && Number(packSize) > 0
        ? packSize
        : null;
}

/** A typed quantity in stock units (3 decimals, as the server keeps it). Unreadable text stays as it is. */
export function inStockUnits(typed: string, factor: string | null): string {
    if (factor === null || typed.trim() === '' || Number.isNaN(Number(typed)))
        return typed;
    return trimmed(toText(mul(dec(typed, 3), dec(factor, 4)), 3));
}

/**
 * How a quantity reads: "2 strip + 5 pcs" for a line typed in packs, otherwise "5 pcs".
 * Like PackQty::label(): whole packs first, then what is left in stock units.
 */
export function packLabel(
    qty: string | number,
    factor: string | number | null | undefined,
    unit: string | null | undefined,
    packUnit: string | null | undefined,
): string {
    const units = dec(qty, 3);
    const f = factor === null || factor === undefined ? 0n : dec(factor, 4);
    const one = dec(1, 0);
    const join = (n: string, u: string | null | undefined) =>
        u ? `${n} ${u}` : n;
    if (f <= 0n || f === one || !packUnit)
        return join(trimmed(toText(units, 3)), unit);
    const packs = units / f; // bigint division: whole packs
    const rest = units - packs * f;
    const parts: string[] = [];
    if (packs > 0n) parts.push(`${packs} ${packUnit}`);
    if (rest > 0n || parts.length === 0)
        parts.push(join(trimmed(toText(rest, 3)), unit));
    return parts.join(' + ');
}
