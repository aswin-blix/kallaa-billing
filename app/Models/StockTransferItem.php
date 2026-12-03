<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTwoStores;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property string $account_id
 * @property string $store_id
 * @property string $to_store_id
 * @property string $stock_transfer_id
 * @property string $product_id
 * @property int $line_no
 * @property numeric-string $qty
 * @property numeric-string $unit_cost
 * @property numeric-string $value
 */
#[Fillable(['account_id', 'store_id', 'to_store_id', 'stock_transfer_id', 'product_id', 'line_no', 'qty', 'unit_cost', 'value'])]
class StockTransferItem extends Model
{
    use BelongsToTwoStores, HasUuids;

    protected function casts(): array
    {
        return ['line_no' => 'integer', 'qty' => 'decimal:3', 'unit_cost' => 'decimal:4', 'value' => 'decimal:2'];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return HasMany<StockTransferBatch, $this> */
    public function batches(): HasMany
    {
        return $this->hasMany(StockTransferBatch::class);
    }
}
