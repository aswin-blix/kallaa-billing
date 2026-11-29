<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A raw item used (in) or a finished item made (out) in a processing entry.
 *
 * @property string $id
 * @property string $account_id
 * @property string $store_id
 * @property string $processing_id
 * @property string $direction in | out
 * @property string $product_id
 * @property int $line_no
 * @property numeric-string $qty
 * @property numeric-string $unit_cost
 * @property numeric-string $value
 * @property numeric-string|null $cost_share_pct
 */
#[Fillable(['account_id', 'store_id', 'processing_id', 'direction', 'product_id', 'line_no', 'qty', 'unit_cost', 'value', 'cost_share_pct'])]
class ProcessingItem extends Model
{
    use BelongsToStore, HasUuids;

    protected function casts(): array
    {
        return [
            'line_no' => 'integer',
            'qty' => 'decimal:3',
            'unit_cost' => 'decimal:4',
            'value' => 'decimal:2',
            'cost_share_pct' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
