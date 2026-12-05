<?php

namespace App\Models;

use App\Casts\PriceCast;
use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A fixed rate for one item in one price list. It wins over the list's "% below" rule.
 *
 * @property string $id
 * @property string $account_id
 * @property string $price_list_id
 * @property string $product_id
 * @property string $price
 * @property Carbon|null $updated_at
 */
#[Fillable(['account_id', 'price_list_id', 'product_id', 'price'])]
class PriceListItem extends Model
{
    use BelongsToAccount, HasUuids;

    protected function casts(): array
    {
        return ['price' => PriceCast::class];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
