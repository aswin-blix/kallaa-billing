<?php

namespace App\Support\Reports\Reports;

use App\Support\BusinessTime;
use App\Support\Reports\Column;
use App\Support\Reports\Report;
use App\Support\Reports\ReportFilters;
use Illuminate\Support\Facades\DB;

/** Daily profit: sales − cost = gross profit, then minus expenses and stock loss. */
class Profit extends Report
{
    public function key(): string
    {
        return 'profit';
    }

    public function title(): string
    {
        return 'Profit and loss';
    }

    public function description(): string
    {
        return 'Day by day: gross profit on sales, minus expenses and stock lost to wastage or counts.';
    }

    public function group(): string
    {
        return 'Accounts';
    }

    public function note(): ?string
    {
        return 'Sales and cost are before GST. Stock loss = wastage plus count differences, at cost.';
    }

    public function columns(ReportFilters $filters): array
    {
        return $this->cols([
            Column::date('date', 'Date'),
            $this->storeColumn($filters),
            Column::money('sales', 'Sales before GST'),
            Column::money('cost', 'Cost of goods'),
            Column::money('gross_profit', 'Gross profit'),
            Column::pct('margin', 'Margin %'),
            Column::money('expenses', 'Expenses'),
            Column::money('stock_loss', 'Stock loss'),
            Column::money('net_profit', 'Net profit'),
        ]);
    }

    public function rows(ReportFilters $filters): array
    {
        $split = $filters->byStore;
        $key = $split ? 'store_id, day' : 'day';

        // Bills less items returned (Phase 12D): a return takes its value off the day it came back, and its
        // cost only when the goods went back on the shelf.
        $sold = DB::table('sales')
            ->where('status', 'completed')
            ->whereIn('store_id', $filters->storeIds)
            ->whereBetween('sale_date', [$filters->from, $filters->to])
            ->selectRaw('store_id, sale_date as day, taxable_amount as sales, cost_amount as cost');
        $returned = DB::table('sale_returns')
            ->whereIn('store_id', $filters->storeIds)
            ->whereBetween('return_date', [$filters->from, $filters->to])
            ->selectRaw('store_id, return_date as day, -taxable_amount, -cost_amount');
        $sales = DB::query()->fromSub($sold->unionAll($returned), 'sr')
            ->selectRaw(($split ? 'store_id, ' : '').'day, sum(sales) as sales, sum(cost) as cost')
            ->groupByRaw($split ? 'store_id, day' : 'day');

        $expenses = DB::table('expenses')
            ->whereNull('cancelled_at')
            ->whereIn('store_id', $filters->storeIds)
            ->whereBetween('spent_on', [$filters->from, $filters->to])
            ->selectRaw(($split ? 'store_id, ' : '').'spent_on as day, sum(amount) as expenses')
            ->groupByRaw($split ? 'store_id, spent_on' : 'spent_on');

        $localDay = sprintf(BusinessTime::SQL_LOCAL_DATE, 'moved_at');
        $loss = DB::table('stock_movements')
            ->whereIn('type', ['wastage', 'adjustment'])
            ->whereIn('store_id', $filters->storeIds)
            ->whereRaw("{$localDay} between ? and ?", [$filters->from, $filters->to])
            ->selectRaw(($split ? 'store_id, ' : '')."{$localDay} as day, -sum(value) as loss")
            ->groupByRaw($split ? "store_id, {$localDay}" : $localDay);

        // Every day (and store) that had any of the three.
        $days = DB::query()->fromSub(
            DB::query()->fromSub($sales, 'a')->selectRaw($key)
                ->union(DB::query()->fromSub($expenses, 'b')->selectRaw($key))
                ->union(DB::query()->fromSub($loss, 'c')->selectRaw($key)),
            'd'
        );

        $on = fn (string $alias) => function ($join) use ($alias, $split): void {
            $join->on("{$alias}.day", '=', 'd.day');
            if ($split) {
                $join->on("{$alias}.store_id", '=', 'd.store_id');
            }
        };

        $gross = 'coalesce(sa.sales, 0) - coalesce(sa.cost, 0)';
        $query = $days
            ->leftJoinSub($sales, 'sa', $on('sa'))
            ->leftJoinSub($expenses, 'ex', $on('ex'))
            ->leftJoinSub($loss, 'lo', $on('lo'))
            ->select(DB::raw('d.day as date'))
            ->selectRaw(self::r2('coalesce(sa.sales, 0)').' as sales')
            ->selectRaw(self::r2('coalesce(sa.cost, 0)').' as cost')
            ->selectRaw(self::r2($gross).' as gross_profit')
            ->selectRaw(self::pctSql($gross, 'coalesce(sa.sales, 0)').' as margin')
            ->selectRaw(self::r2('coalesce(ex.expenses, 0)').' as expenses')
            ->selectRaw(self::r2('coalesce(lo.loss, 0)').' as stock_loss')
            ->selectRaw(self::r2("{$gross} - coalesce(ex.expenses, 0) - coalesce(lo.loss, 0)").' as net_profit')
            ->orderBy('d.day');

        if ($split) {
            $query->addSelect('d.store_id');
        }

        return $this->fetch($query, $filters);
    }
}
