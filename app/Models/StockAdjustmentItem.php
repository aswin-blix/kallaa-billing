<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One product line of a stock count or wastage entry.
 *
 * @property string $id
 * @property string $account_id
 * @property string $store_id
 * @property string $stock_adjustment_id
 * @property string $product_id
 * @property int $line_no
 * @property numeric-string $qty_before
 * @property numeric-string|null $counted_qty
 * @property numeric-string $qty
 * @property numeric-string $unit_cost
 * @property numeric-string $value
 * @property string|null $reason
 * @property string|null $batch_id the batch counted or written off (Phase 12E)
 */
#[Fillable(['account_id', 'store_id', 'stock_adjustment_id', 'product_id', 'line_no', 'qty_before', 'counted_qty', 'qty', 'unit_cost', 'value', 'reason', 'batch_id'])]
class StockAdjustmentItem extends Model
{
    use BelongsToStore, HasUuids;

    protected function casts(): array
    {
        return [
            'line_no' => 'integer',
            'qty_before' => 'decimal:3',
            'counted_qty' => 'decimal:3',
            'qty' => 'decimal:3',
            'unit_cost' => 'decimal:4',
            'value' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return BelongsTo<StockBatch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(StockBatch::class, 'batch_id');
    }
}
