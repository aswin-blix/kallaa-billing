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
 * @property string $id
 * @property string $account_id
 * @property string|null $store_id
 * @property string $product_id
 * @property string $field
 * @property string|null $old_value
 * @property string|null $new_value
 * @property string $source
 * @property int|null $changed_by
 * @property Carbon $created_at
 */
#[Fillable(['account_id', 'store_id', 'product_id', 'field', 'old_value', 'new_value', 'source', 'changed_by'])]
class PriceChange extends Model
{
    use BelongsToAccount, HasUuids;

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['old_value' => PriceCast::class, 'new_value' => PriceCast::class, 'created_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
