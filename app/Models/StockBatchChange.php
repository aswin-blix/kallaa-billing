<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A batch's expiry date or MRP corrected by hand (Phase 12E). Written once, never changed.
 *
 * @property string $id
 * @property string $account_id
 * @property string $store_id
 * @property string $batch_id
 * @property string $field expiry_date | mrp
 * @property string|null $old_value
 * @property string|null $new_value
 * @property int|null $changed_by
 * @property Carbon $created_at
 */
#[Fillable(['account_id', 'store_id', 'batch_id', 'field', 'old_value', 'new_value', 'changed_by'])]
class StockBatchChange extends Model
{
    use BelongsToStore, HasUuids;

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
