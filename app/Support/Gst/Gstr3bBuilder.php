<?php

namespace App\Support\Gst;

/**
 * A worksheet for GSTR-3B (the monthly summary return and payment):
 *  - 3.1(a) taxable sales and the tax on them, 3.1(c) exempt / nil sales — from GSTR-1, because the
 *    portal fills GSTR-3B from GSTR-1 and (from the July 2025 period) does not let it be edited;
 *  - 4(A)(5) input tax credit — from the uploaded GSTR-2B, or the purchase entries until it is uploaded;
 *  - 6.1 tax to pay after using the credit in the order the law sets (CGST Act s.49(5), s.49A, Rule 88A):
 *    IGST credit pays IGST first, then CGST and SGST; CGST credit pays CGST then IGST; SGST credit pays
 *    SGST then IGST; CGST credit never pays SGST or the other way round.
 *
 * It does not know the balance already lying in the credit ledger, interest, late fees or reverse-charge
 * tax: the portal adds those.
 */
class Gstr3bBuilder
{
    /**
     * @param  array<string, mixed>  $g1  from Gstr1Builder::build()
     * @param  array{source: string, igst: string, cgst: string, sgst: string, total: string, not_claimed: string}  $credit
     * @return array<string, mixed>
     */
    public function build(array $g1, array $credit): array
    {
        $tax = ['igst' => (string) $g1['totals']['igst'], 'cgst' => (string) $g1['totals']['cgst'], 'sgst' => (string) $g1['totals']['sgst']];
        $itc = ['igst' => self::floor0($credit['igst']), 'cgst' => self::floor0($credit['cgst']), 'sgst' => self::floor0($credit['sgst'])];

        $due = ['igst' => self::floor0($tax['igst']), 'cgst' => self::floor0($tax['cgst']), 'sgst' => self::floor0($tax['sgst'])];
        $left = $itc;
        $use = function (string $from, string $against) use (&$due, &$left): void {
            $amount = Num::cmp($left[$from], $due[$against], 2) < 0 ? $left[$from] : $due[$against];
            $left[$from] = Num::sub($left[$from], $amount, 2);
            $due[$against] = Num::sub($due[$against], $amount, 2);
        };
        $use('igst', 'igst');
        $use('igst', 'cgst');
        $use('igst', 'sgst');
        $use('cgst', 'cgst');
        $use('cgst', 'igst');
        $use('sgst', 'sgst');
        $use('sgst', 'igst');

        $taxable = (string) $g1['totals']['taxable'];
        $exempt = (string) $g1['totals']['exempt'];
        $turnover = Num::add($taxable, $exempt, 2);

        return [
            'outward' => ['taxable' => $taxable, ...$tax, 'total' => self::sum($tax)],
            'exempt' => $exempt,
            'exempt_share' => Num::cmp($turnover, '0', 2) > 0 ? Num::div(Num::mul($exempt, '100', 4), $turnover, 1) : '0.0',
            'credit' => [...$itc, 'total' => self::sum($itc), 'source' => $credit['source'], 'not_claimed' => $credit['not_claimed']],
            'payable' => [...$due, 'total' => self::sum($due)],
            'credit_left' => [...$left, 'total' => self::sum($left)],
        ];
    }

    /** @param array<string, string> $parts */
    private static function sum(array $parts): string
    {
        $sum = '0.00';
        foreach ($parts as $part) {
            $sum = Num::add($sum, $part, 2);
        }

        return $sum;
    }

    private static function floor0(string $value): string
    {
        return Num::cmp($value, '0', 2) < 0 ? '0.00' : Num::add($value, '0', 2);
    }
}
