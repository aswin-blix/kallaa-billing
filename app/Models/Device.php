<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A billing counter (browser or tablet) registered to one store.
 *
 * @property string $id
 * @property string $account_id
 * @property string $store_id
 * @property string $device_key
 * @property string $name
 * @property string $status pending | approved | revoked
 * @property string|null $counter_code
 * @property int|null $approved_by
 * @property Carbon|null $approved_at
 * @property Carbon|null $last_seen_at
 * @property string|null $user_agent
 */
#[Fillable(['account_id', 'store_id', 'device_key', 'name', 'status', 'counter_code', 'approved_by', 'approved_at', 'last_seen_at', 'user_agent'])]
class Device extends Model
{
    use BelongsToStore, HasUuids;

    protected function casts(): array
    {
        return [
            'approved_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }

    /** URLs only open counters of the store you are working in. */
    public function resolveRouteBinding($value, $field = null): ?Model
    {
        return static::query()
            ->where('store_id', app(TenantContext::class)->currentStoreId())
            ->where($field ?? $this->getRouteKeyName(), $value)
            ->firstOrFail();
    }
}
