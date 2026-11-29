<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A stock count (stock set to what was counted) or wastage (stock removed with a reason).
 *
 * @property string $id
 * @property string $account_id
 * @property string $store_id
 * @property string $number
 * @property string $kind count | wastage
 * @property Carbon $adjusted_on
 * @property int $item_count
 * @property numeric-string $value
 * @property string|null $notes
 * @property int|null $created_by
 * @property Carbon $created_at
 */
#[Fillable(['account_id', 'store_id', 'number', 'kind', 'adjusted_on', 'item_count', 'value', 'notes', 'created_by'])]
class StockAdjustment extends Model
{
    use BelongsToStore, HasUuids;

    protected function casts(): array
    {
        return [
            'adjusted_on' => 'date',
            'item_count' => 'integer',
            'value' => 'decimal:2',
        ];
    }

    public const KINDS = ['count', 'wastage'];

    public const REASONS = ['expired', 'damaged', 'spoiled', 'theft', 'sample', 'other'];

    /** English labels (translation keys); keep in step with resources/js/lib/stock.ts. */
    public const REASON_LABELS = [
        'expired' => 'Expired',
        'damaged' => 'Damaged',
        'spoiled' => 'Spoiled',
        'theft' => 'Theft / missing',
        'sample' => 'Sample / own use',
        'other' => 'Other',
    ];

    /** URLs only open documents of the store you are working in. */
    public function resolveRouteBinding($value, $field = null): ?Model
    {
        return static::query()
            ->where('store_id', app(TenantContext::class)->currentStoreId())
            ->where($field ?? $this->getRouteKeyName(), $value)
            ->firstOrFail();
    }

    /** @return HasMany<StockAdjustmentItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(StockAdjustmentItem::class)->orderBy('line_no');
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
