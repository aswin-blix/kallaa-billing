<?php

namespace App\Support\Reports\Reports;

use App\Support\BusinessTime;
use App\Support\Reports\Column;
use App\Support\Reports\Report;
use App\Support\Reports\ReportFilters;
use Illuminate\Support\Facades\DB;

/** Stock lost per product: wastage and stock-count differences, at cost. */
class StockLoss extends Report
{
    public function key(): string
    {
        return 'stock-loss';
    }

    public function title(): string
    {
        return 'Wastage and stock loss';
    }

    public function description(): string
    {
        return 'Wastage and stock-count shortages per product, at cost, biggest loss first.';
    }

    public function group(): string
    {
        return 'Stock';
    }

    public function filters(): array
    {
        return ['dates', 'category', 'by_store'];
    }

    public function columns(ReportFilters $filters): array
    {
        return $this->cols([
            $this->storeColumn($filters),
            Column::text('code', 'Code'),
            Column::text('name', 'Product'),
            Column::qty('wasted_qty', 'Wasted qty', false),
            Column::money('wastage', 'Wastage'),
            Column::money('shortage', 'Count shortage'),
            Column::money('excess', 'Count excess'),
            Column::money('loss', 'Net loss'),
        ]);
    }

    public function rows(ReportFilters $filters): array
    {
        $day = sprintf(BusinessTime::SQL_LOCAL_DATE, 'm.moved_at');
        $wastage = "coalesce(-sum(m.value) filter (where m.type = 'wastage'), 0)";
        $shortage = "coalesce(-sum(m.value) filter (where m.type = 'adjustment' and m.qty < 0), 0)";
        $excess = "coalesce(sum(m.value) filter (where m.type = 'adjustment' and m.qty > 0), 0)";

        $query = DB::table('stock_movements as m')
            ->join('products as p', 'p.id', '=', 'm.product_id')
            ->whereIn('m.type', ['wastage', 'adjustment'])
            ->whereRaw("{$day} between ? and ?", [$filters->from, $filters->to])
            ->select('p.code', 'p.name')
            ->selectRaw("round(coalesce(-sum(m.qty) filter (where m.type = 'wastage'), 0), 3) as wasted_qty")
            ->selectRaw(self::r2($wastage).' as wastage')
            ->selectRaw(self::r2($shortage).' as shortage')
            ->selectRaw(self::r2($excess).' as excess')
            ->selectRaw(self::r2("{$wastage} + {$shortage} - {$excess}").' as loss')
            ->groupBy('p.id', 'p.code', 'p.name')
            ->orderByRaw("{$wastage} + {$shortage} - {$excess} desc");

        $this->inStores($query, $filters, 'm.store_id');
        $this->inCategory($query, $filters, 'p.category_id');
        $this->splitByStore($query, $filters, 'm.store_id');

        return $this->fetch($query, $filters);
    }
}
