<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A named set of rates for some customers ("Wholesale", "Dealer"). See App\Support\Sales\PriceLists.
 *
 * @property string $id
 * @property string $account_id
 * @property string $name
 * @property string $discount_pct
 * @property bool $is_active
 * @property Carbon|null $updated_at
 */
#[Fillable(['account_id', 'name', 'discount_pct', 'is_active'])]
class PriceList extends Model
{
    use BelongsToAccount, HasUuids;

    protected function casts(): array
    {
        return ['discount_pct' => 'decimal:2', 'is_active' => 'boolean'];
    }

    /** @return HasMany<PriceListItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(PriceListItem::class);
    }
}
