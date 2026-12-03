<?php

namespace App\Support\Returns;

/**
 * The part of a bill line that a return takes, in proportion to the quantity, so that the returns of
 * a line never add up to more (or less) than the line: the return that brings the quantity up to the
 * whole line takes exactly what is left, and paise never drift.
 */
final class LineShare
{
    /**
     * @param  numeric-string  $total  the line's amount
     * @param  numeric-string  $taken  what earlier returns already took of it
     * @param  numeric-string  $qtyAfter  quantity returned so far, this return included
     * @param  numeric-string  $base  the line's quantity that carries the amount
     * @return numeric-string
     */
    public static function of(string $total, string $taken, string $qtyAfter, string $base): string
    {
        $left = bcsub($total, $taken, 2);
        if (bccomp($base, '0', 3) <= 0 || bccomp($qtyAfter, $base, 3) >= 0) {
            return $left;
        }
        $share = bcsub(bcround(bcdiv(bcmul($total, $qtyAfter, 8), $base, 8), 2), $taken, 2);

        // Never below zero, never more than what is left.
        if (bccomp($share, '0', 2) < 0) {
            return '0.00';
        }

        return bccomp($share, $left, 2) > 0 ? $left : $share;
    }
}
