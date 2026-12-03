<?php

namespace App\Support\Gst;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Figures for CMP-08, the quarterly statement of a composition shop: the quarter's sales and the tax on
 * them. A trader pays 1% (0.5% CGST + 0.5% SGST) of the turnover of taxable goods; exempt goods are
 * left out of the tax base (CGST Rules, Rule 7). A composition bill carries no tax, so "taxable" here
 * means the product has a GST rate above 0% in the catalogue today.
 *
 * Bills cancelled in a later month reduce the quarter in which their credit note was made, and items
 * returned reduce the quarter of the return.
 */
class Cmp08Builder
{
    public const RATE = '1'; // per cent, half CGST and half SGST

    /** @return array{bills: int, turnover: string, taxable_turnover: string, exempt_turnover: string, cgst: string, sgst: string, tax: string} */
    public function build(GstScope $scope, GstPeriod $period): array
    {
        $base = fn () => DB::table('sale_items as i')
            ->join('sales as s', 's.id', '=', 'i.sale_id')
            ->join('products as p', 'p.id', '=', 'i.product_id')
            ->whereIn('s.store_id', $scope->storeIds)
            ->where('s.is_tax_invoice', false)
            ->selectRaw('count(distinct s.id) as bills')
            ->selectRaw('coalesce(round(sum(CASE WHEN p.gst_rate > 0 THEN i.line_total ELSE 0 END), 2), 0) as taxable')
            ->selectRaw('coalesce(round(sum(CASE WHEN p.gst_rate > 0 THEN 0 ELSE i.line_total END), 2), 0) as exempt');

        $sold = $base()
            ->whereBetween('s.sale_date', [$period->from, $period->to])
            ->where(fn (Builder $q) => $q->where('s.status', 'completed')->orWhereNotNull('s.credit_note_number'))
            ->first();
        $returned = $base()
            ->whereNotNull('s.credit_note_number')
            ->whereBetween('s.credit_note_date', [$period->from, $period->to])
            ->first();
        // Items returned in the quarter (Phase 12D).
        $itemsBack = DB::table('sale_return_items as i')
            ->join('sale_returns as r', 'r.id', '=', 'i.sale_return_id')
            ->join('products as p', 'p.id', '=', 'i.product_id')
            ->whereIn('r.store_id', $scope->storeIds)
            ->where('r.is_tax_invoice', false)
            ->whereBetween('r.return_date', [$period->from, $period->to])
            ->selectRaw('coalesce(round(sum(CASE WHEN p.gst_rate > 0 THEN i.line_total ELSE 0 END), 2), 0) as taxable')
            ->selectRaw('coalesce(round(sum(CASE WHEN p.gst_rate > 0 THEN 0 ELSE i.line_total END), 2), 0) as exempt')
            ->first();

        $taxable = Num::sub(Num::sub((string) ($sold->taxable ?? '0'), (string) ($returned->taxable ?? '0'), 2), (string) ($itemsBack->taxable ?? '0'), 2);
        $exempt = Num::sub(Num::sub((string) ($sold->exempt ?? '0'), (string) ($returned->exempt ?? '0'), 2), (string) ($itemsBack->exempt ?? '0'), 2);
        $taxBase = Num::cmp($taxable, '0', 2) > 0 ? $taxable : '0.00';
        // Half of 1% each, rounded to the paisa.
        $half = Num::div(Num::add(Num::mul($taxBase, self::RATE, 4), '1', 4), '200', 2);

        return [
            'bills' => (int) ($sold->bills ?? 0),
            'turnover' => Num::add($taxable, $exempt, 2),
            'taxable_turnover' => $taxable,
            'exempt_turnover' => $exempt,
            'cgst' => $half,
            'sgst' => $half,
            'tax' => Num::mul($half, '2', 2),
        ];
    }
}
