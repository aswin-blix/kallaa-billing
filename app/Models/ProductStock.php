<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Cached on-hand quantity and weighted average cost of one product in one store.
 * Only App\Support\Stock\StockLedger writes it, in the same transaction as the movement.
 *
 * @property string $account_id
 * @property string $store_id
 * @property string $product_id
 * @property numeric-string $qty
 * @property numeric-string $avg_cost
 * @property Carbon|null $last_moved_at
 */
#[Fillable(['account_id', 'store_id', 'product_id', 'qty', 'avg_cost', 'last_moved_at'])]
class ProductStock extends Model
{
    use BelongsToStore;

    protected $primaryKey = 'product_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['qty' => 'decimal:3', 'avg_cost' => 'decimal:4', 'last_moved_at' => 'datetime'];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
