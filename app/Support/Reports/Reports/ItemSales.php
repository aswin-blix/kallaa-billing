<?php

namespace App\Support\Reports\Reports;

use App\Support\Reports\Column;
use App\Support\Reports\Report;
use App\Support\Reports\ReportFilters;
use Illuminate\Support\Facades\DB;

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
        return ['dates', 'category', 'by_store'];
    }

    public function note(): ?string
    {
        return 'Profit = sales before GST − cost at the average cost when sold.';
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
        $cost = 'sum(i.qty * i.unit_cost)';

        $query = DB::table('sale_items as i')
            ->join('sales as s', 's.id', '=', 'i.sale_id')
            ->join('products as p', 'p.id', '=', 'i.product_id')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->leftJoin('units as u', 'u.id', '=', 'p.unit_id')
            ->where('s.status', 'completed')
            ->whereBetween('s.sale_date', [$filters->from, $filters->to])
            ->select('p.code', 'p.name')
            ->selectRaw("coalesce(c.name, '') as category, coalesce(u.short_name, '') as unit")
            ->selectRaw('round(sum(i.qty), 3) as qty')
            ->selectRaw(self::r2('sum(i.line_total)').' as sales')
            ->selectRaw(self::r2('sum(i.taxable_amount)').' as taxable')
            ->selectRaw(self::r2($cost).' as cost')
            ->selectRaw(self::r2("sum(i.taxable_amount) - {$cost}").' as profit')
            ->selectRaw(self::pctSql("sum(i.taxable_amount) - {$cost}", 'sum(i.taxable_amount)').' as margin')
            ->groupBy('p.id', 'p.code', 'p.name', 'c.name', 'u.short_name')
            ->orderByRaw('sum(i.line_total) desc');

        $this->inStores($query, $filters, 's.store_id');
        $this->inCategory($query, $filters, 'p.category_id');
        $this->splitByStore($query, $filters, 's.store_id');

        return $this->fetch($query, $filters);
    }
}
