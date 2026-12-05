<?php

namespace App\Support\Sales;

use App\Support\Money\LineAmount;
use App\Support\Money\Spread;
use App\Support\Stock\StockLedger;
use InvalidArgumentException;

/**
 * Works out bill line and total amounts. The billing screen mirrors this logic
 * (resources/js/lib/sale.ts) so the cashier sees the same numbers before saving.
 *
 * Per line:  gross = qty × rate ÷ rate_per (LineAmount: a rate per pack rounds down);  line discount = gross × disc%;  net = gross − line discount
 *            bill discount is spread over lines by net value (Spread: leftover paise to the biggest
 *            lines, never more than a line's own value)
 *            after = net − bill discount share
 *            bill of supply (store has no GSTIN) → no tax, taxable = after
 *            rate includes tax → taxable = after × 100 / (100 + gst%), tax = after − taxable
 *            rate excludes tax → taxable = after, tax = taxable × gst%
 * Bill:      tax split CGST/SGST half each, or all IGST for an inter-state customer;
 *            grand total = sum of line totals, rounded to the rupee.
 */
class SaleCalculator
{
    /**
     * @param  list<array<string, mixed>>  $lines  qty, rate, rate_per (default 1), discount_pct, gst_rate, price_includes_tax
     * @return array{lines: list<array<string, mixed>>, totals: array<string, mixed>}
     */
    public function calculate(array $lines, mixed $billDiscount, bool $isTaxInvoice, bool $isInterstate): array
    {
        $out = [];
        $sumNet = '0';

        foreach ($lines as $line) {
            $qty = StockLedger::dec(self::scalar($line['qty'] ?? 0), 3);
            $rate = StockLedger::dec(self::scalar($line['rate'] ?? 0), 2);
            $ratePer = StockLedger::dec(self::scalar($line['rate_per'] ?? 1), 4);
            $pct = StockLedger::dec(self::scalar($line['discount_pct'] ?? 0), 2);
            $gst = $isTaxInvoice ? StockLedger::dec(self::scalar($line['gst_rate'] ?? 0), 2) : '0.00';

            $gross = LineAmount::of($qty, $rate, $ratePer);
            $discount = bcround(bcdiv(bcmul($gross, $pct, 8), '100', 8), 2);
            $net = bcsub($gross, $discount, 2);
            $sumNet = bcadd($sumNet, $net, 2);

            $out[] = [
                'qty' => $qty,
                'rate' => $rate,
                'rate_per' => $ratePer,
                'discount_pct' => $pct,
                'discount_amount' => $discount,
                'gst_rate' => $gst,
                'price_includes_tax' => (bool) ($line['price_includes_tax'] ?? true),
                'gross_amount' => $gross,
                'net' => $net,
            ];
        }

        $billDiscount = StockLedger::dec(self::scalar($billDiscount), 2);
        if (bccomp($billDiscount, '0', 2) < 0 || bccomp($billDiscount, $sumNet, 2) > 0) {
            throw new InvalidArgumentException('Bill discount must be between zero and the bill value.');
        }

        $sum = ['gross' => '0', 'discount' => '0', 'taxable' => '0', 'tax' => '0', 'total' => '0', 'qty' => '0'];
        $shares = Spread::of($billDiscount, array_map(fn (array $l) => bccomp($l['net'], '0', 2) > 0 ? $l['net'] : '0.00', $out), capAtWeight: true);

        foreach ($out as $i => $line) {
            $share = $shares[$i];
            $after = bcsub($line['net'], $share, 2);

            if ($line['price_includes_tax']) {
                $taxable = bcround(bcdiv(bcmul($after, '100', 8), bcadd('100', $line['gst_rate'], 8), 8), 2);
                $tax = bcsub($after, $taxable, 2);
            } else {
                $taxable = $after;
                $tax = bcround(bcdiv(bcmul($taxable, $line['gst_rate'], 8), '100', 8), 2);
            }

            unset($out[$i]['net']);
            $out[$i]['bill_discount_share'] = $share;
            $out[$i]['taxable_amount'] = $taxable;
            $out[$i]['tax_amount'] = $tax;
            $out[$i]['line_total'] = bcadd($taxable, $tax, 2);

            $sum['gross'] = bcadd($sum['gross'], $line['gross_amount'], 2);
            $sum['discount'] = bcadd($sum['discount'], $line['discount_amount'], 2);
            $sum['taxable'] = bcadd($sum['taxable'], $taxable, 2);
            $sum['tax'] = bcadd($sum['tax'], $tax, 2);
            $sum['total'] = bcadd($sum['total'], $out[$i]['line_total'], 2);
            $sum['qty'] = bcadd($sum['qty'], $line['qty'], 3);
        }

        if ($isInterstate) {
            [$cgst, $sgst, $igst] = ['0.00', '0.00', $sum['tax']];
        } else {
            $cgst = bcround(bcdiv($sum['tax'], '2', 8), 2);
            $sgst = bcsub($sum['tax'], $cgst, 2);
            $igst = '0.00';
        }

        $grand = bcround($sum['total'], 0);

        return [
            'lines' => $out,
            'totals' => [
                'item_count' => count($out),
                'total_qty' => $sum['qty'],
                'gross_amount' => $sum['gross'],
                'line_discount' => $sum['discount'],
                'bill_discount' => $billDiscount,
                'taxable_amount' => $sum['taxable'],
                'cgst_amount' => $cgst,
                'sgst_amount' => $sgst,
                'igst_amount' => $igst,
                'round_off' => bcsub($grand, $sum['total'], 2),
                'grand_total' => bcadd($grand, '0', 2),
            ],
        ];
    }

    private static function scalar(mixed $value): string|int|float|null
    {
        return is_string($value) || is_int($value) || is_float($value) ? $value : null;
    }
}
