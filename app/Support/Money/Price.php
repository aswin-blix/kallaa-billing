<?php

namespace App\Support\Money;

use App\Support\Stock\StockLedger;

/**
 * A price: a rate, an MRP, a selling or purchase price, a price-list rate. Kept to 6 decimals per stock
 * unit, so a pack price shared over its pieces adds back up exactly (₹50 a strip of 15 = 3.333333 a
 * tablet; 15 tablets = 49.999995, billed as ₹50.00). Amounts worked out from a price are still rounded to
 * the paisa. Mirrored by PRICE_PLACES in resources/js/lib/decimal.ts.
 */
final class Price
{
    public const SCALE = 6;

    /**
     * A price read from input, to 6 decimals.
     *
     * @return numeric-string
     */
    public static function of(string|int|float|null $value): string
    {
        return StockLedger::dec($value, self::SCALE);
    }

    /** Compare two prices (like bccomp): -1, 0 or 1. */
    public static function compare(string|int|float|null $a, string|int|float|null $b): int
    {
        return bccomp(self::of($a), self::of($b), self::SCALE);
    }

    /**
     * A price as people read it: at least 2 decimals, more only when it has them
     * ("50.000000" → "50.00", "8.250000" → "8.25", "3.333333" stays).
     *
     * @return numeric-string
     */
    public static function show(string|int|float|null $value): string
    {
        $exact = self::of($value);
        // The decimals it has: ".333333" → 6, ".250000" → 2, ".000000" → 0.
        $decimals = strlen(rtrim((string) strstr($exact, '.'), '0')) - 1;

        return bcadd($exact, '0', max(2, $decimals));
    }
}
