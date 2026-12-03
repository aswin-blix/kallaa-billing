/**
 * Sizes on the billing screen (Phase 12F). Items that are sizes of one group are shown together:
 * one row with a button per size ("Chilli Powder: 50 g · 100 g · 1 kg") instead of three rows.
 * An item without a group, or the only size of a group that matched, stays a row of its own.
 */
export type Sized = {
    id: string;
    price: string;
    group_id?: string | null;
    group_name?: string | null;
    group_name_ta?: string | null;
    size?: string | null;
};

export type SizeEntry<T extends Sized> =
    | { kind: 'item'; item: T }
    | {
          kind: 'group';
          id: string;
          name: string;
          name_ta: string | null;
          items: T[];
      };

/** Keeps the order of first appearance; sizes inside a group go from the cheapest up. */
export function groupBySize<T extends Sized>(items: T[]): SizeEntry<T>[] {
    const counts = new Map<string, number>();
    for (const item of items) {
        if (item.group_id) {
            counts.set(item.group_id, (counts.get(item.group_id) ?? 0) + 1);
        }
    }

    const entries: SizeEntry<T>[] = [];
    const groups = new Map<string, Extract<SizeEntry<T>, { kind: 'group' }>>();
    for (const item of items) {
        const id = item.group_id;
        if (!id || (counts.get(id) ?? 0) < 2) {
            entries.push({ kind: 'item', item });
            continue;
        }
        let group = groups.get(id);
        if (!group) {
            group = {
                kind: 'group',
                id,
                name: item.group_name ?? '',
                name_ta: item.group_name_ta ?? null,
                items: [],
            };
            groups.set(id, group);
            entries.push(group);
        }
        group.items.push(item);
    }
    for (const group of groups.values()) {
        group.items.sort((a, b) => Number(a.price) - Number(b.price));
    }
    return entries;
}

/** The items in the order the rows and size buttons show them (for arrow keys and Enter). */
export function flattenSizes<T extends Sized>(entries: SizeEntry<T>[]): T[] {
    return entries.flatMap((e) => (e.kind === 'item' ? [e.item] : e.items));
}
