<?php

namespace App\Models\Concerns;

use App\Support\Numbering\AccountCodes;
use Illuminate\Database\Eloquent\Model;

/**
 * Fills `code` with the next account code (P-0001 ...) when left blank.
 * The model declares: protected static string $codeKind = 'product';
 *
 * @mixin Model
 */
trait HasAccountCode
{
    public static function bootHasAccountCode(): void
    {
        static::creating(function (Model $model): void {
            $code = trim((string) $model->getAttribute('code'));

            $model->setAttribute('code', $code !== ''
                ? strtoupper($code)
                : app(AccountCodes::class)->next(static::$codeKind, (string) $model->getAttribute('account_id'), static::class));
        });
    }
}
