import { describe, expect, it } from 'vitest';
import { flattenSizes, groupBySize } from './sizes';

const item = (id: string, price: string, group?: string) => ({
    id,
    price,
    group_id: group ?? null,
    group_name: group ? `Group ${group}` : null,
    group_name_ta: null,
    size: group ? id : null,
});

describe('groupBySize', () => {
    it('puts the sizes of one group together, cheapest first, where the first one was', () => {
        const entries = groupBySize([
            item('rice', '50'),
            item('1kg', '380', 'chilli'),
            item('soap', '30'),
            item('50g', '22', 'chilli'),
        ]);
        expect(entries.map((e) => e.kind)).toEqual(['item', 'group', 'item']);
        const group = entries[1];
        expect(group.kind === 'group' && group.name).toBe('Group chilli');
        expect(group.kind === 'group' && group.items.map((i) => i.id)).toEqual([
            '50g',
            '1kg',
        ]);
    });

    it('a single matching size stays a plain row', () => {
        const entries = groupBySize([item('100g', '42', 'chilli')]);
        expect(entries).toEqual([
            { kind: 'item', item: item('100g', '42', 'chilli') },
        ]);
    });

    it('flattens in the order shown, for the arrow keys', () => {
        const entries = groupBySize([
            item('1kg', '380', 'chilli'),
            item('rice', '50'),
            item('50g', '22', 'chilli'),
        ]);
        expect(flattenSizes(entries).map((i) => i.id)).toEqual([
            '50g',
            '1kg',
            'rice',
        ]);
    });
});
