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
 * Raw items turned into finished ones (e.g. whole chicken → curry cut). Input cost moves to the outputs.
 *
 * @property string $id
 * @property string $account_id
 * @property string $store_id
 * @property string $number
 * @property Carbon $processed_on
 * @property numeric-string $input_qty
 * @property numeric-string $output_qty
 * @property numeric-string $input_value
 * @property numeric-string $yield_pct
 * @property string|null $notes
 * @property int|null $created_by
 * @property Carbon $created_at
 */
#[Fillable(['account_id', 'store_id', 'number', 'processed_on', 'input_qty', 'output_qty', 'input_value', 'yield_pct', 'notes', 'created_by'])]
class Processing extends Model
{
    use BelongsToStore, HasUuids;

    protected function casts(): array
    {
        return [
            'processed_on' => 'date',
            'input_qty' => 'decimal:3',
            'output_qty' => 'decimal:3',
            'input_value' => 'decimal:2',
            'yield_pct' => 'decimal:2',
        ];
    }

    /** URLs only open documents of the store you are working in. */
    public function resolveRouteBinding($value, $field = null): ?Model
    {
        return static::query()
            ->where('store_id', app(TenantContext::class)->currentStoreId())
            ->where($field ?? $this->getRouteKeyName(), $value)
            ->firstOrFail();
    }

    /** @return HasMany<ProcessingItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(ProcessingItem::class)->orderBy('line_no');
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
