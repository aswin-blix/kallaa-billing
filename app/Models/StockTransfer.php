<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTwoStores;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Stock sent from one store (store_id) to another of the same account (to_store_id).
 * In transit → Received (stock in at the receiver) or Cancelled (stock back at the sender).
 *
 * @property string $id
 * @property string $account_id
 * @property string $store_id
 * @property string $to_store_id
 * @property string $number
 * @property string $status
 * @property Carbon $sent_on
 * @property int $item_count
 * @property numeric-string $value
 * @property string|null $notes
 * @property int|null $sent_by
 * @property int|null $received_by
 * @property Carbon|null $received_at
 * @property int|null $cancelled_by
 * @property Carbon|null $cancelled_at
 * @property Carbon $created_at
 */
#[Fillable(['account_id', 'store_id', 'to_store_id', 'number', 'status', 'sent_on', 'item_count', 'value', 'notes', 'sent_by', 'received_by', 'received_at', 'cancelled_by', 'cancelled_at'])]
class StockTransfer extends Model
{
    use BelongsToTwoStores, HasUuids;

    public const IN_TRANSIT = 'in_transit';

    public const RECEIVED = 'received';

    public const CANCELLED = 'cancelled';

    protected function casts(): array
    {
        return [
            'sent_on' => 'date',
            'item_count' => 'integer',
            'value' => 'decimal:2',
            'received_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /** URLs open transfers sent from or to the store you are working in. */
    public function resolveRouteBinding($value, $field = null): ?Model
    {
        $current = app(TenantContext::class)->currentStoreId();

        return static::query()
            ->where(fn ($q) => $q->where('store_id', $current)->orWhere('to_store_id', $current))
            ->where($field ?? $this->getRouteKeyName(), $value)
            ->firstOrFail();
    }

    /** @return BelongsTo<Store, $this> */
    public function fromStore(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'store_id');
    }

    /** @return BelongsTo<Store, $this> */
    public function toStore(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'to_store_id');
    }

    /** @return HasMany<StockTransferItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(StockTransferItem::class)->orderBy('line_no');
    }

    /** @return BelongsTo<User, $this> */
    public function sentBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    /** @return BelongsTo<User, $this> */
    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }
}
