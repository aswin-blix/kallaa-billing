<?php

namespace App\Support\Reports\Reports;

use App\Support\Reports\Column;
use App\Support\Reports\Report;
use App\Support\Reports\ReportFilters;
use Illuminate\Support\Facades\DB;

/** Day by day: bills, discount, tax, net sales and how they were paid. */
class SalesSummary extends Report
{
    public function key(): string
    {
        return 'sales-summary';
    }

    public function title(): string
    {
        return 'Sales summary';
    }

    public function description(): string
    {
        return 'Day by day: bills, discounts, tax, net sales and how customers paid.';
    }

    public function group(): string
    {
        return 'Sales';
    }

    public function note(): ?string
    {
        return 'Cancelled bills are left out. Returns are counted on the day the items came back. Credit = the part of the bill not paid at the counter.';
    }

    public function columns(ReportFilters $filters): array
    {
        return $this->cols([
            Column::date('date', 'Date'),
            $this->storeColumn($filters),
            Column::int('bills', 'Bills'),
            Column::money('gross', 'Gross'),
            Column::money('discount', 'Discount'),
            Column::money('taxable', 'Taxable'),
            Column::money('tax', 'GST'),
            Column::money('net', 'Net sales'),
            Column::money('returns', 'Returns'),
            Column::money('net_after_returns', 'After returns'),
            Column::money('cash', 'Cash'),
            Column::money('upi', 'UPI'),
            Column::money('card', 'Card'),
            Column::money('other', 'Other'),
            Column::money('credit', 'Credit'),
        ]);
    }

    public function rows(ReportFilters $filters): array
    {
        $split = $filters->byStore;
        $key = $split ? 'store_id, day' : 'day';

        $paid = DB::table('sale_payments')
            ->whereNull('receipt_id')
            ->groupBy('sale_id')
            ->select('sale_id')
            ->selectRaw("sum(amount) filter (where kind = 'cash') as cash")
            ->selectRaw("sum(amount) filter (where kind = 'upi') as upi")
            ->selectRaw("sum(amount) filter (where kind = 'card') as card")
            ->selectRaw("sum(amount) filter (where kind not in ('cash', 'upi', 'card')) as other")
            ->selectRaw('sum(amount) as total');

        $bills = DB::table('sales as s')
            ->leftJoinSub($paid, 'p', 'p.sale_id', '=', 's.id')
            ->where('s.status', 'completed')
            ->whereIn('s.store_id', $filters->storeIds)
            ->whereBetween('s.sale_date', [$filters->from, $filters->to])
            ->selectRaw(($split ? 's.store_id, ' : '').'s.sale_date as day')
            ->selectRaw('count(*) as bills')
            ->selectRaw('sum(s.gross_amount) as gross')
            ->selectRaw('sum(s.line_discount + s.bill_discount) as discount')
            ->selectRaw('sum(s.taxable_amount) as taxable')
            ->selectRaw('sum(s.cgst_amount + s.sgst_amount + s.igst_amount) as tax')
            ->selectRaw('sum(s.grand_total) as net')
            ->selectRaw('coalesce(sum(p.cash), 0) as cash, coalesce(sum(p.upi), 0) as upi, coalesce(sum(p.card), 0) as card, coalesce(sum(p.other), 0) as other')
            ->selectRaw('sum(s.grand_total) - coalesce(sum(p.total), 0) as credit')
            ->groupByRaw($split ? 's.store_id, s.sale_date' : 's.sale_date');

        // Items returned, on the day they came back (Phase 12D).
        $returns = DB::table('sale_returns')
            ->whereIn('store_id', $filters->storeIds)
            ->whereBetween('return_date', [$filters->from, $filters->to])
            ->selectRaw(($split ? 'store_id, ' : '').'return_date as day, sum(grand_total) as returns')
            ->groupByRaw($split ? 'store_id, return_date' : 'return_date');

        $days = DB::query()->fromSub(
            DB::query()->fromSub($bills, 'a')->selectRaw($key)->union(DB::query()->fromSub($returns, 'b')->selectRaw($key)),
            'd'
        );
        $on = fn (string $alias) => function ($join) use ($alias, $split): void {
            $join->on("{$alias}.day", '=', 'd.day');
            if ($split) {
                $join->on("{$alias}.store_id", '=', 'd.store_id');
            }
        };

        $query = $days
            ->leftJoinSub($bills, 'b', $on('b'))
            ->leftJoinSub($returns, 'r', $on('r'))
            ->select(DB::raw('d.day as date'))
            ->selectRaw('coalesce(b.bills, 0) as bills');
        foreach (['gross', 'discount', 'taxable', 'tax', 'net'] as $column) {
            $query->selectRaw(self::r2("coalesce(b.{$column}, 0)")." as {$column}");
        }
        $query->selectRaw(self::r2('coalesce(r.returns, 0)').' as returns')
            ->selectRaw(self::r2('coalesce(b.net, 0) - coalesce(r.returns, 0)').' as net_after_returns');
        foreach (['cash', 'upi', 'card', 'other', 'credit'] as $column) {
            $query->selectRaw(self::r2("coalesce(b.{$column}, 0)")." as {$column}");
        }
        $query->orderBy('d.day');
        if ($split) {
            $query->addSelect('d.store_id');
        }

        return $this->fetch($query, $filters);
    }
}
