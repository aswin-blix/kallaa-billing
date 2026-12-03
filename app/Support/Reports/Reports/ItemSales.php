<?php

namespace App\Support\Reports\Reports;

use App\Support\Reports\Column;
use App\Support\Reports\Report;
use App\Support\Reports\ReportFilters;

/** What sold, how much, and the profit on each item (best sellers first). */
class ItemSales extends Report
{
    public function key(): string
    {
        return 'item-sales';
    }

    public function title(): string
    {
        return 'Item-wise sales and profit';
    }

    public function description(): string
    {
        return 'Quantity, sales, cost and profit for each product, best sellers first.';
    }

    public function group(): string
    {
        return 'Sales';
    }

    public function filters(): array
    {
        return ['dates', 'category', 'by_store', 'sizes_together'];
    }

    public function note(): ?string
    {
        return 'Profit = sales before GST − cost at the average cost when sold. Items returned are taken off on the day they came back.';
    }

    public function columns(ReportFilters $filters): array
    {
        return $this->cols([
            $this->storeColumn($filters),
            Column::text('code', 'Code'),
            Column::text('name', 'Product'),
            Column::text('category', 'Category'),
            Column::qty('qty', 'Qty', false),
            Column::text('unit', 'Unit'),
            Column::money('sales', 'Sales'),
            Column::money('taxable', 'Before GST'),
            Column::money('cost', 'Cost'),
            Column::money('profit', 'Profit'),
            Column::pct('margin', 'Margin %'),
        ]);
    }

    public function rows(ReportFilters $filters): array
    {
        $cost = 'sum(i.cost)';

        $query = self::saleLines($filters)
            ->join('products as p', 'p.id', '=', 'i.product_id')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->leftJoin('units as u', 'u.id', '=', 'p.unit_id');

        if ($filters->sizesTogether) {
            // One row per product with sizes (the sizes added up); other products as they are.
            // Quantities are added only when every size is sold in the same unit.
            $query->leftJoin('product_groups as g', 'g.id', '=', 'p.group_id')
                ->selectRaw("CASE WHEN g.id IS NULL THEN max(p.code) ELSE '' END as code")
                ->selectRaw('coalesce(g.name, max(p.name)) as name')
                ->selectRaw("coalesce(c.name, '') as category")
                ->selectRaw("CASE WHEN count(DISTINCT p.unit_id) = 1 THEN coalesce(max(u.short_name), '') ELSE '' END as unit")
                ->selectRaw('CASE WHEN count(DISTINCT p.unit_id) = 1 THEN round(sum(i.qty), 3) END as qty')
                ->groupByRaw('coalesce(g.id, p.id), g.id, g.name, c.name');
        } else {
            $query->select('p.code', 'p.name')
                ->selectRaw("coalesce(c.name, '') as category, coalesce(u.short_name, '') as unit")
                ->selectRaw('round(sum(i.qty), 3) as qty')
                ->groupBy('p.id', 'p.code', 'p.name', 'c.name', 'u.short_name');
        }

        $query
            ->selectRaw(self::r2('sum(i.line_total)').' as sales')
            ->selectRaw(self::r2('sum(i.taxable_amount)').' as taxable')
            ->selectRaw(self::r2($cost).' as cost')
            ->selectRaw(self::r2("sum(i.taxable_amount) - {$cost}").' as profit')
            ->selectRaw(self::pctSql("sum(i.taxable_amount) - {$cost}", 'sum(i.taxable_amount)').' as margin')
            ->orderByRaw('sum(i.line_total) desc');

        $this->inCategory($query, $filters, 'p.category_id');
        $this->splitByStore($query, $filters, 'i.store_id');

        return $this->fetch($query, $filters);
    }
}
