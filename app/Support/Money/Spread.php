<?php

namespace App\Support\Money;

/**
 * Splits an amount over lines in proportion to their weights, to the paisa, so the shares add up
 * exactly. Each share is rounded; the paise left over go one at a time to the biggest lines.
 *
 * Shares never cross zero: a positive amount gives shares ≥ 0 and a negative one shares ≤ 0 and never
 * more negative than the line's own weight. With $capAtWeight a share is also never bigger than its
 * line (a bill discount can't make a line negative). A line with no weight gets nothing.
 *
 * Mirrored by spread() in resources/js/lib/decimal.ts.
 */
class Spread
{
    /**
     * @param  numeric-string  $amount  2 decimals
     * @param  list<numeric-string>  $weights  2 decimals, ≥ 0
     * @return list<numeric-string>
     */
    public static function of(string $amount, array $weights, bool $capAtWeight = false): array
    {
        $total = '0';
        foreach ($weights as $w) {
            $total = bcadd($total, $w, 2);
        }
        if (bccomp($amount, '0', 2) === 0 || bccomp($total, '0', 2) <= 0) {
            return array_fill(0, count($weights), '0.00');
        }

        $negative = bccomp($amount, '0', 2) < 0;
        $shares = [];
        $given = '0';
        foreach ($weights as $w) {
            $share = bcround(bcdiv(bcmul($amount, $w, 8), $total, 8), 2);
            $shares[] = $share;
            $given = bcadd($given, $share, 2);
        }

        // Biggest lines first (first line wins a tie).
        $order = array_keys($weights);
        usort($order, fn (int $a, int $b) => bccomp($weights[$b], $weights[$a], 2) ?: $a <=> $b);

        $left = bcsub($amount, $given, 2);
        $step = bccomp($left, '0', 2) > 0 ? '0.01' : '-0.01';
        for ($guard = 0; bccomp($left, '0', 2) !== 0 && $guard < 100; $guard++) {
            $moved = false;
            foreach ($order as $i) {
                if (bccomp($left, '0', 2) === 0) {
                    break;
                }
                $next = bcadd($shares[$i], $step, 2);
                $low = $negative ? bcsub('0', $weights[$i], 2) : '0';
                $high = $negative || $capAtWeight ? ($negative ? '0' : $weights[$i]) : null;
                if (bccomp($weights[$i], '0', 2) <= 0 || bccomp($next, $low, 2) < 0 || ($high !== null && bccomp($next, $high, 2) > 0)) {
                    continue;
                }
                $shares[$i] = $next;
                $left = bcsub($left, $step, 2);
                $moved = true;
            }
            if (! $moved) {
                break;
            }
        }

        return array_values($shares);
    }
}
