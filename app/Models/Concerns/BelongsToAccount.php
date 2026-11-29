<?php

namespace App\Models\Concerns;

use App\Models\Account;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

/**
 * Scopes a model to the current account and fills account_id on create.
 * The database's row-level security enforces the same rule underneath.
 *
 * @mixin Model
 */
trait BelongsToAccount
{
    public static function bootBelongsToAccount(): void
    {
        static::addGlobalScope('account', function (Builder $query): void {
            $context = app(TenantContext::class);

            if ($context->isSystem()) {
                return;
            }

            $column = $query->getModel()->qualifyColumn(static::accountColumn());

            $context->hasAccount()
                ? $query->where($column, $context->accountId())
                : $query->whereRaw('1 = 0'); // no context: fail closed
        });

        static::creating(function (Model $model): void {
            $column = static::accountColumn();
            $context = app(TenantContext::class);

            if (blank($model->getAttribute($column))) {
                if ($context->isSystem() && method_exists($model, 'allowsNullAccount') && $model->allowsNullAccount()) {
                    return;
                }
                if (! $context->hasAccount()) {
                    throw new RuntimeException('Cannot create '.class_basename($model).' without an account.');
                }
                $model->setAttribute($column, $context->accountId());
            }

            if (! $context->isSystem() && $model->getAttribute($column) !== $context->accountId()) {
                throw new RuntimeException('Cannot create '.class_basename($model).' for another account.');
            }
        });
    }

    protected static function accountColumn(): string
    {
        return 'account_id';
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
