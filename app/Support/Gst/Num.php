<?php

namespace App\Support\Gst;

use App\Support\Stock\StockLedger;

/**
 * Exact decimal maths for the GST figures. Values from the database arrive as strings (or null);
 * each is read as a decimal first, so the bc* functions always get a number.
 */
final class Num
{
    /** @return numeric-string */
    public static function add(string|int|float|null $a, string|int|float|null $b, int $scale = 2): string
    {
        return bcadd(self::of($a), self::of($b), $scale);
    }

    /** @return numeric-string */
    public static function sub(string|int|float|null $a, string|int|float|null $b, int $scale = 2): string
    {
        return bcsub(self::of($a), self::of($b), $scale);
    }

    /** @return numeric-string */
    public static function mul(string|int|float|null $a, string|int|float|null $b, int $scale = 2): string
    {
        return bcmul(self::of($a), self::of($b), $scale);
    }

    /** @return numeric-string */
    public static function div(string|int|float|null $a, string|int|float|null $b, int $scale = 2): string
    {
        return bcdiv(self::of($a), self::of($b), $scale);
    }

    public static function cmp(string|int|float|null $a, string|int|float|null $b, int $scale = 2): int
    {
        return bccomp(self::of($a), self::of($b), $scale);
    }

    /** @return numeric-string */
    public static function abs(string|int|float|null $a, int $scale = 2): string
    {
        return self::cmp($a, 0, $scale) < 0 ? self::mul($a, -1, $scale) : self::add($a, 0, $scale);
    }

    /** @return numeric-string */
    private static function of(string|int|float|null $value): string
    {
        return StockLedger::dec($value, 6);
    }
}
