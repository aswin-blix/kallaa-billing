<?php

namespace App\Support\Reports\Reports;

use App\Support\Reports\Column;
use App\Support\Reports\Report;
use App\Support\Reports\ReportFilters;
use Illuminate\Support\Facades\DB;

/** Stock on hand today by category: value at cost and at selling price. */
class StockValuation extends Report
{
    public function key(): string
    {
        return 'stock-valuation';
    }

    public function title(): string
    {
        return 'Stock valuation';
    }

    public function description(): string
    {
        return 'Stock on hand today by category, valued at average cost and at selling price.';
    }

    public function group(): string
    {
        return 'Stock';
    }

    public function filters(): array
    {
        return ['category', 'by_store'];
    }

    public function note(): ?string
    {
        return 'As of now. Negative stock counts as zero. Selling value uses the store price when set.';
    }

    public function columns(ReportFilters $filters): array
    {
        return $this->cols([
            $this->storeColumn($filters),
            Column::text('category', 'Category'),
            Column::int('products', 'Products in stock'),
            Column::money('cost_value', 'Value at cost'),
            Column::money('sell_value', 'Value at selling price'),
            Column::money('margin', 'Expected margin'),
        ]);
    }

    public function rows(ReportFilters $filters): array
    {
        $qty = 'greatest(ps.qty, 0)';
        // A price per pack is for price_per stock units (decision #108).
        $price = '(coalesce(sp.selling_price, p.selling_price) / p.price_per)';

        $query = DB::table('product_stocks as ps')
            ->join('products as p', 'p.id', '=', 'ps.product_id')
            ->leftJoin('store_products as sp', fn ($j) => $j->on('sp.product_id', '=', 'ps.product_id')->on('sp.store_id', '=', 'ps.store_id'))
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->where('p.track_stock', true)
            ->selectRaw("coalesce(c.name, '—') as category")
            ->selectRaw('count(*) filter (where ps.qty > 0) as products')
            ->selectRaw(self::r2("sum({$qty} * ps.avg_cost)").' as cost_value')
            ->selectRaw(self::r2("sum({$qty} * {$price})").' as sell_value')
            ->selectRaw(self::r2("sum({$qty} * {$price}) - sum({$qty} * ps.avg_cost)").' as margin')
            ->groupBy('c.name')
            ->orderByRaw("sum({$qty} * ps.avg_cost) desc");

        $this->inStores($query, $filters, 'ps.store_id');
        $this->inCategory($query, $filters, 'p.category_id');
        $this->splitByStore($query, $filters, 'ps.store_id');

        return $this->fetch($query, $filters);
    }
}
