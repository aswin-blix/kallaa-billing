<?php

namespace App\Support\Reports\Reports;

use App\Support\Reports\Column;
use App\Support\Reports\Report;
use App\Support\Reports\ReportFilters;
use App\Support\Stock\StockLedger;
use Illuminate\Support\Facades\DB;

/** Sales and profit per category, with each category's share of sales. */
class CategorySales extends Report
{
    public function key(): string
    {
        return 'category-sales';
    }

    public function title(): string
    {
        return 'Category-wise sales';
    }

    public function description(): string
    {
        return 'Sales, profit and share of sales for each category.';
    }

    public function group(): string
    {
        return 'Sales';
    }

    public function columns(ReportFilters $filters): array
    {
        return $this->cols([
            $this->storeColumn($filters),
            Column::text('category', 'Category'),
            Column::int('products', 'Products sold', false),
            Column::money('sales', 'Sales'),
            Column::money('taxable', 'Before GST'),
            Column::money('profit', 'Profit'),
            Column::pct('margin', 'Margin %'),
            Column::pct('share', 'Share of sales %'),
        ]);
    }

    public function rows(ReportFilters $filters): array
    {
        $cost = 'sum(i.qty * i.unit_cost)';

        $query = DB::table('sale_items as i')
            ->join('sales as s', 's.id', '=', 'i.sale_id')
            ->join('products as p', 'p.id', '=', 'i.product_id')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->where('s.status', 'completed')
            ->whereBetween('s.sale_date', [$filters->from, $filters->to])
            ->selectRaw("coalesce(c.name, '—') as category")
            ->selectRaw('count(distinct i.product_id) as products')
            ->selectRaw(self::r2('sum(i.line_total)').' as sales')
            ->selectRaw(self::r2('sum(i.taxable_amount)').' as taxable')
            ->selectRaw(self::r2("sum(i.taxable_amount) - {$cost}").' as profit')
            ->selectRaw(self::pctSql("sum(i.taxable_amount) - {$cost}", 'sum(i.taxable_amount)').' as margin')
            ->groupBy('c.name')
            ->orderByRaw('sum(i.line_total) desc');

        $this->inStores($query, $filters, 's.store_id');
        $this->splitByStore($query, $filters, 's.store_id');

        $rows = $this->fetch($query, $filters);
        $total = array_reduce($rows, fn (string $sum, array $r) => bcadd($sum, StockLedger::dec($r['sales'], 2), 2), '0');

        return array_map(fn (array $r) => [
            ...$r,
            'share' => bccomp($total, '0', 2) === 0 ? '0.0' : bcdiv(bcmul(StockLedger::dec($r['sales'], 2), '100', 4), $total, 1),
        ], $rows);
    }
}
