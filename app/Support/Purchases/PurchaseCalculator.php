<?php

namespace App\Support\Purchases;

use App\Support\Money\LineAmount;
use App\Support\Money\Spread;
use App\Support\Stock\StockLedger;
use InvalidArgumentException;

/**
 * Works out purchase line and bill totals. The Vue form mirrors this logic
 * (resources/js/lib/purchase.ts) so the user sees the same numbers before saving.
 *
 * Per line:  gross = qty × rate ÷ rate_per (LineAmount: a rate per pack rounds down);  discount = gross × disc%;  net = gross − discount
 *            prices exclude tax → taxable = net, tax = taxable × gst%
 *            prices include tax → taxable = net × 100 / (100 + gst%), tax = net − taxable
 * Bill:      tax is split CGST/SGST half each, or all IGST for inter-state suppliers;
 *            grand total = taxable + tax + other charges, rounded to the rupee.
 * Unit cost: (taxable [+ tax when the store can't claim GST input credit] + share of other charges) ÷ (qty + free qty)
 */
class PurchaseCalculator
{
    /**
     * @param  list<array<string, mixed>>  $lines  qty, free_qty, rate, rate_per (default 1), discount_pct, gst_rate
     * @return array{lines: list<array<string, numeric-string>>, totals: array<string, numeric-string>}
     */
    public function calculate(array $lines, bool $pricesIncludeTax, bool $isInterstate, mixed $otherCharges, bool $claimsInputTax): array
    {
        $out = [];
        $sum = ['gross' => '0', 'discount' => '0', 'taxable' => '0', 'tax' => '0'];

        foreach ($lines as $line) {
            $qty = StockLedger::dec(self::scalar($line['qty'] ?? 0), 3);
            $free = StockLedger::dec(self::scalar($line['free_qty'] ?? 0), 3);
            $rate = StockLedger::dec(self::scalar($line['rate'] ?? 0), 4);
            $ratePer = StockLedger::dec(self::scalar($line['rate_per'] ?? 1), 4);
            $disc = StockLedger::dec(self::scalar($line['discount_pct'] ?? 0), 2);
            $gst = StockLedger::dec(self::scalar($line['gst_rate'] ?? 0), 2);

            $gross = LineAmount::of($qty, $rate, $ratePer);
            $discount = bcround(bcdiv(bcmul($gross, $disc, 8), '100', 8), 2);
            $net = bcsub($gross, $discount, 2);

            if ($pricesIncludeTax) {
                $taxable = bcround(bcdiv(bcmul($net, '100', 8), bcadd('100', $gst, 8), 8), 2);
                $tax = bcsub($net, $taxable, 2);
            } else {
                $taxable = $net;
                $tax = bcround(bcdiv(bcmul($taxable, $gst, 8), '100', 8), 2);
            }

            $out[] = [
                'qty' => $qty,
                'free_qty' => $free,
                'rate' => $rate,
                'rate_per' => $ratePer,
                'discount_pct' => $disc,
                'gst_rate' => $gst,
                'gross_amount' => $gross,
                'discount_amount' => $discount,
                'taxable_amount' => $taxable,
                'tax_amount' => $tax,
                'line_total' => bcadd($taxable, $tax, 2),
            ];

            $sum['gross'] = bcadd($sum['gross'], $gross, 2);
            $sum['discount'] = bcadd($sum['discount'], $discount, 2);
            $sum['taxable'] = bcadd($sum['taxable'], $taxable, 2);
            $sum['tax'] = bcadd($sum['tax'], $tax, 2);
        }

        $other = StockLedger::dec(self::scalar($otherCharges), 2);

        // A negative charge (a discount on the whole bill) can't be more than the goods are worth.
        if (bccomp($other, '0', 2) < 0 && bccomp(bcadd($sum['taxable'], $other, 2), '0', 2) < 0) {
            throw new InvalidArgumentException('A negative other charge cannot be more than the taxable value.');
        }

        // Spread other charges over lines by taxable value (Spread: leftover paise to the biggest lines).
        $shares = Spread::of($other, array_map(fn (array $l) => bccomp($l['taxable_amount'], '0', 2) > 0 ? $l['taxable_amount'] : '0.00', $out));
        foreach ($out as $i => $line) {
            $share = $shares[$i];

            $landed = bcadd($line['taxable_amount'], $share, 2);
            if (! $claimsInputTax) {
                $landed = bcadd($landed, $line['tax_amount'], 2);
            }

            $units = bcadd($line['qty'], $line['free_qty'], 3);
            $out[$i]['unit_cost'] = bcround(bcdiv($landed, $units, 8), 4);
        }

        if ($isInterstate) {
            $cgst = '0.00';
            $sgst = '0.00';
            $igst = $sum['tax'];
        } else {
            $cgst = bcround(bcdiv($sum['tax'], '2', 8), 2);
            $sgst = bcsub($sum['tax'], $cgst, 2);
            $igst = '0.00';
        }

        $total = bcadd(bcadd($sum['taxable'], $sum['tax'], 2), $other, 2);
        $grand = bcround($total, 0);

        return [
            'lines' => $out,
            'totals' => [
                'gross_amount' => $sum['gross'],
                'discount_amount' => $sum['discount'],
                'taxable_amount' => $sum['taxable'],
                'cgst_amount' => $cgst,
                'sgst_amount' => $sgst,
                'igst_amount' => $igst,
                'other_charges' => $other,
                'round_off' => bcsub($grand, $total, 2),
                'grand_total' => bcadd($grand, '0', 2),
            ],
        ];
    }

    private static function scalar(mixed $value): string|int|float|null
    {
        return is_string($value) || is_int($value) || is_float($value) ? $value : null;
    }
}
