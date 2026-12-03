<?php

namespace App\Support\Reports\Reports;

use App\Support\Reports\Column;
use App\Support\Reports\Report;
use App\Support\Reports\ReportFilters;
use App\Support\Stock\StockLedger;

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
        $cost = 'sum(i.cost)';

        $query = self::saleLines($filters)
            ->join('products as p', 'p.id', '=', 'i.product_id')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->selectRaw("coalesce(c.name, '—') as category")
            ->selectRaw('count(distinct i.product_id) as products')
            ->selectRaw(self::r2('sum(i.line_total)').' as sales')
            ->selectRaw(self::r2('sum(i.taxable_amount)').' as taxable')
            ->selectRaw(self::r2("sum(i.taxable_amount) - {$cost}").' as profit')
            ->selectRaw(self::pctSql("sum(i.taxable_amount) - {$cost}", 'sum(i.taxable_amount)').' as margin')
            ->groupBy('c.name')
            ->orderByRaw('sum(i.line_total) desc');

        $this->splitByStore($query, $filters, 'i.store_id');

        $rows = $this->fetch($query, $filters);
        $total = array_reduce($rows, fn (string $sum, array $r) => bcadd($sum, StockLedger::dec($r['sales'], 2), 2), '0');

        return array_map(fn (array $r) => [
            ...$r,
            'share' => bccomp($total, '0', 2) === 0 ? '0.0' : bcdiv(bcmul(StockLedger::dec($r['sales'], 2), '100', 4), $total, 1),
        ], $rows);
    }
}
