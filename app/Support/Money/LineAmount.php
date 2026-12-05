<?php

namespace App\Support\Money;

/**
 * What a line comes to before discounts: qty × rate ÷ rate_per, to the paisa (decision #108).
 *
 * rate_per is what the rate is for, in stock units: 1 for an ordinary item, 15 for a rate per strip of 15
 * tablets. A rate for one stock unit is rounded half away from zero, as always. A rate for a pack is
 * rounded down: a loose part of a pack may not cost more than its share of the printed price
 * (Drugs (Prices Control) Order 2013, para 29: no "price which exceeds the pro-rata price"). 5 tablets
 * of a ₹50 strip of 15 are ₹16.66, not ₹16.67; a whole strip is still exactly ₹50.00.
 *
 * Mirrored by lineAmount() in resources/js/lib/decimal.ts.
 */
final class LineAmount
{
    /**
     * @param  numeric-string  $qty  in stock units
     * @param  numeric-string  $rate
     * @param  numeric-string  $ratePer
     * @return numeric-string
     */
    public static function of(string $qty, string $rate, string $ratePer = '1'): string
    {
        $exact = bcmul($qty, $rate, 8);
        if (bccomp($ratePer, '1', 4) === 0) {
            return bcround($exact, 2);
        }

        // bcdiv truncates: for an amount ≥ 0 that is rounding down.
        return bcdiv($exact, $ratePer, 2);
    }
}
