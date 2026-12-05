<?php

namespace App\Support\Catalogue;

use App\Models\PriceChange;

/** Records every change to a selling price, purchase price or MRP. */
class PriceHistory
{
    public const FIELDS = ['selling_price', 'purchase_price', 'mrp'];

    /**
     * @param  array<string, mixed>  $before  field => old value
     * @param  array<string, mixed>  $after  field => new value
     */
    public function record(string $productId, array $before, array $after, string $source, ?int $userId, ?string $storeId = null): void
    {
        foreach (self::FIELDS as $field) {
            if (! array_key_exists($field, $after)) {
                continue;
            }

            $old = self::normalise($before[$field] ?? null);
            $new = self::normalise($after[$field]);

            if ($old === $new) {
                continue;
            }

            PriceChange::query()->create([
                'store_id' => $storeId,
                'product_id' => $productId,
                'field' => $field,
                'old_value' => $old,
                'new_value' => $new,
                'source' => $source,
                'changed_by' => $userId,
            ]);
        }
    }

    private static function normalise(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : number_format((float) $value, 2, '.', '');
    }
}
