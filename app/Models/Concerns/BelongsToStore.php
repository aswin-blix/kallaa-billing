<?php

namespace App\Models\Concerns;

use App\Models\Store;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

/**
 * Scopes a model to the stores the user may see and fills store_id with the
 * current store on create. Row-level security enforces the same rule.
 *
 * @mixin Model
 */
trait BelongsToStore
{
    use BelongsToAccount;

    public static function bootBelongsToStore(): void
    {
        static::addGlobalScope('store', function (Builder $query): void {
            $context = app(TenantContext::class);

            if ($context->isSystem()) {
                return;
            }

            $column = $query->getModel()->qualifyColumn('store_id');
            $storeIds = $context->storeIds();

            $storeIds === []
                ? $query->whereRaw('1 = 0')
                : $query->whereIn($column, $storeIds);
        });

        static::creating(function (Model $model): void {
            $context = app(TenantContext::class);

            if (blank($model->getAttribute('store_id'))) {
                $model->setAttribute('store_id', $context->requireCurrentStoreId());
            }

            if (! $context->isSystem() && ! in_array($model->getAttribute('store_id'), $context->storeIds(), true)) {
                throw new RuntimeException('Cannot create '.class_basename($model).' for a store outside this login.');
            }
        });
    }

    /** @return BelongsTo<Store, $this> */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }
}
