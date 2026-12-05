<?php

namespace App\Models;

use App\Casts\PriceCast;
use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A store's own price / minimum stock for a catalogue product. Null = use the catalogue value.
 *
 * @property string $account_id
 * @property string $store_id
 * @property string $product_id
 * @property string|null $selling_price
 * @property string|null $mrp
 * @property string|null $min_stock
 * @property bool $is_active
 */
#[Fillable(['account_id', 'store_id', 'product_id', 'selling_price', 'mrp', 'min_stock', 'is_active'])]
class StoreProduct extends Model
{
    use BelongsToStore;

    protected $primaryKey = 'product_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected function casts(): array
    {
        return ['selling_price' => PriceCast::class, 'mrp' => PriceCast::class, 'min_stock' => 'decimal:3', 'is_active' => 'boolean'];
    }
}
