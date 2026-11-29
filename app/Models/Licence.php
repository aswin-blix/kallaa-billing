<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Carbon\CarbonImmutable;
use Database\Factories\LicenceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $account_id
 * @property string $store_id
 * @property string $plan
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable $expires_on
 * @property int $max_devices
 * @property string $status
 */
#[Fillable(['account_id', 'store_id', 'plan', 'starts_on', 'expires_on', 'max_devices', 'status'])]
class Licence extends Model
{
    use BelongsToStore, HasUuids;

    /** @use HasFactory<LicenceFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'starts_on' => 'immutable_date',
            'expires_on' => 'immutable_date',
            'max_devices' => 'integer',
        ];
    }

    /** Whole days until expiry, counting today; negative once expired. */
    public function daysLeft(?CarbonImmutable $today = null): int
    {
        $today ??= CarbonImmutable::today();

        return (int) $today->startOfDay()->diffInDays($this->expires_on->startOfDay(), false);
    }

    public function isUsable(?CarbonImmutable $today = null): bool
    {
        return $this->status === 'active' && $this->daysLeft($today) >= 0;
    }

    /** @return BelongsTo<Store, $this> */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }
}
