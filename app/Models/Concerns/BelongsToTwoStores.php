<?php

namespace App\Models\Concerns;

use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * For rows shared by a sending store (store_id) and a receiving store (to_store_id):
 * visible when the user may see either store. Row-level security (Rls::forTwoStoreTable) matches.
 *
 * @mixin Model
 */
trait BelongsToTwoStores
{
    use BelongsToAccount;

    public static function bootBelongsToTwoStores(): void
    {
        static::addGlobalScope('stores', function (Builder $query): void {
            $context = app(TenantContext::class);

            if ($context->isSystem()) {
                return;
            }

            $storeIds = $context->storeIds();
            if ($storeIds === []) {
                $query->whereRaw('1 = 0');

                return;
            }

            $model = $query->getModel();
            $query->where(fn (Builder $q) => $q
                ->whereIn($model->qualifyColumn('store_id'), $storeIds)
                ->orWhereIn($model->qualifyColumn('to_store_id'), $storeIds));
        });

        static::creating(function (Model $model): void {
            $context = app(TenantContext::class);

            if (blank($model->getAttribute('store_id'))) {
                $model->setAttribute('store_id', $context->requireCurrentStoreId());
            }

            if (! $context->isSystem() && ! in_array($model->getAttribute('store_id'), $context->storeIds(), true)) {
                throw new RuntimeException('Cannot send from a store outside this login.');
            }
        });
    }
}
