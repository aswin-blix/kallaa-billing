<?php

namespace App\Casts;

use App\Support\Money\Price;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * A price column (numeric(16,6), see App\Support\Money\Price): read back with only the decimals it has,
 * at least 2 ("50.00", "8.25", "3.333333"), so screens and prints that showed "50.00" still do.
 *
 * @implements CastsAttributes<numeric-string|null, string|int|float|null>
 */
class PriceCast implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : Price::show((string) $value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null || $value === '' ? null : Price::of(is_numeric($value) ? $value : (string) $value);
    }
}
