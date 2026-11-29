<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An offline bill the server could not save. Kept with the counter's data until a manager
 * accepts it (saved as a bill) or discards it.
 *
 * @property string $id the counter's bill id
 * @property string $account_id
 * @property string $store_id
 * @property string|null $device_id
 * @property int|null $user_id
 * @property string|null $number
 * @property numeric-string|null $grand_total
 * @property array<string, mixed> $payload
 * @property string $error
 * @property int $attempts
 * @property string $status open | accepted | discarded
 * @property int|null $resolved_by
 * @property Carbon|null $resolved_at
 * @property string|null $resolution_note
 * @property Carbon $created_at
 */
#[Fillable(['id', 'account_id', 'store_id', 'device_id', 'user_id', 'number', 'grand_total', 'payload', 'error', 'attempts', 'status', 'resolved_by', 'resolved_at', 'resolution_note'])]
class SyncFailure extends Model
{
    use BelongsToStore;

    public $incrementing = false;

    protected $keyType = 'string';

    public const OPEN = 'open';

    public const ACCEPTED = 'accepted';

    public const DISCARDED = 'discarded';

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'grand_total' => 'decimal:2',
            'attempts' => 'integer',
            'resolved_at' => 'datetime',
        ];
    }

    /** URLs only open failures of the store you are working in. */
    public function resolveRouteBinding($value, $field = null): ?Model
    {
        return static::query()
            ->where('store_id', app(TenantContext::class)->currentStoreId())
            ->where($field ?? $this->getRouteKeyName(), $value)
            ->firstOrFail();
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
