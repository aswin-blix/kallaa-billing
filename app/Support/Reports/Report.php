<?php

namespace App\Support\Reports;

use App\Models\Category;
use App\Support\Stock\StockLedger;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * A report: a title, the filters it uses, its columns and its rows.
 * The same data feeds the screen, the Excel download and the print / PDF view.
 *
 * Money and quantities come back from SQL as numeric strings and stay strings
 * (rounded in SQL), so totals are exact.
 */
abstract class Report
{
    public const MAX_ROWS = 5000;

    /** URL key, e.g. "sales-summary". */
    abstract public function key(): string;

    /** English title (translation key). */
    abstract public function title(): string;

    /** One line under the title (translation key). */
    abstract public function description(): string;

    /** Sales | GST | Purchases | Accounts | Stock */
    abstract public function group(): string;

    /** @return list<Column> */
    abstract public function columns(ReportFilters $filters): array;

    /** @return list<array<string, mixed>> */
    abstract public function rows(ReportFilters $filters): array;

    /**
     * Which filters the screen shows: dates, category, by_store.
     *
     * @return list<string>
     */
    public function filters(): array
    {
        return ['dates', 'by_store'];
    }

    /** A short note under the table (translation key), or null. */
    public function note(): ?string
    {
        return null;
    }

    /**
     * Sum of every column marked as a total.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<Column>  $columns
     * @return array<string, string>
     */
    public function totals(array $rows, array $columns): array
    {
        $totals = [];
        foreach ($columns as $column) {
            if (! $column->total) {
                continue;
            }
            $scale = $column->type === 'qty' ? 3 : ($column->type === 'int' ? 0 : 2);
            $sum = '0';
            foreach ($rows as $row) {
                $value = $row[$column->key] ?? null;
                if (is_numeric($value)) {
                    $sum = bcadd($sum, StockLedger::dec($value, $scale), $scale);
                }
            }
            $totals[$column->key] = $sum;
        }

        return $totals;
    }

    /**
     * Store column: for summaries only when split per store; for lists ($always) whenever
     * several stores are included.
     */
    protected function storeColumn(ReportFilters $filters, bool $always = false): ?Column
    {
        return ($always ? $filters->isConsolidated() : $filters->byStore) ? Column::text('store', 'Store') : null;
    }

    /**
     * Group a summary query per store when the report is split per store.
     *
     * @param  literal-string  $column
     */
    protected function splitByStore(Builder $query, ReportFilters $filters, string $column): Builder
    {
        return $filters->byStore ? $query->addSelect(DB::raw("{$column} as store_id"))->groupBy($column) : $query;
    }

    /**
     * Columns with nulls (optional ones) removed.
     *
     * @param  list<Column|null>  $columns
     * @return list<Column>
     */
    protected function cols(array $columns): array
    {
        return array_values(array_filter($columns));
    }

    /** Restrict a query to the report's stores. */
    protected function inStores(Builder $query, ReportFilters $filters, string $column): Builder
    {
        return $query->whereIn($column, $filters->storeIds);
    }

    /** Restrict to a category and its sub-categories. */
    protected function inCategory(Builder $query, ReportFilters $filters, string $column): Builder
    {
        if ($filters->category === null) {
            return $query;
        }

        $ids = Category::query()
            ->where('id', $filters->category)
            ->orWhere('parent_id', $filters->category)
            ->pluck('id')
            ->all();

        return $query->whereIn($column, $ids);
    }

    /**
     * Rows as plain arrays, with the store name filled in from store_id when present.
     *
     * @return list<array<string, mixed>>
     */
    protected function fetch(Builder $query, ReportFilters $filters): array
    {
        $names = $filters->isConsolidated() ? $filters->storeNames() : [];

        $rows = array_values($query->limit(self::MAX_ROWS)->get()->map(function (object $row) use ($names): array {
            $data = (array) $row;
            if (array_key_exists('store_id', $data)) {
                $data['store'] = $names[$data['store_id']] ?? '';
                unset($data['store_id']);
            }

            return $data;
        })->all());

        // Split per store: keep each store's rows together (the sort is stable, so the
        // report's own order stays within each store).
        if ($filters->byStore) {
            usort($rows, fn (array $a, array $b) => strcmp((string) ($a['store'] ?? ''), (string) ($b['store'] ?? '')));
        }

        return $rows;
    }

    /**
     * Lines sold in the period less lines returned in it (Phase 12D), as one source "i" for item, category,
     * GST and HSN reports. Returned lines are negative and dated on the day of the return; their cost is
     * negative only when the goods went back on the shelf (damaged goods stay a cost).
     * Columns: store_id, sale_id, day, product_id, hsn, gst_rate, qty, line_total, taxable_amount,
     * tax_amount, cost, is_interstate, customer_gstin, is_tax_invoice, is_return.
     */
    protected static function saleLines(ReportFilters $filters): Builder
    {
        $sold = DB::table('sale_items as si')
            ->join('sales as s', 's.id', '=', 'si.sale_id')
            ->where('s.status', 'completed')
            ->whereIn('s.store_id', $filters->storeIds)
            ->whereBetween('s.sale_date', [$filters->from, $filters->to])
            ->selectRaw('s.store_id, s.id as sale_id, s.sale_date as day, si.product_id, si.hsn, si.gst_rate, si.qty, si.line_total, si.taxable_amount, si.tax_amount')
            ->selectRaw('si.qty * si.unit_cost as cost, s.is_interstate, s.customer_gstin, s.is_tax_invoice, false as is_return');

        $returned = DB::table('sale_return_items as ri')
            ->join('sale_returns as r', 'r.id', '=', 'ri.sale_return_id')
            ->whereIn('r.store_id', $filters->storeIds)
            ->whereBetween('r.return_date', [$filters->from, $filters->to])
            ->selectRaw('r.store_id, r.sale_id, r.return_date as day, ri.product_id, ri.hsn, ri.gst_rate, -ri.qty, -ri.line_total, -ri.taxable_amount, -ri.tax_amount')
            ->selectRaw('CASE WHEN ri.restock THEN -ri.qty * ri.unit_cost ELSE 0 END, r.is_interstate, r.customer_gstin, r.is_tax_invoice, true');

        return DB::query()->fromSub($sold->unionAll($returned), 'i');
    }

    /**
     * `round(expr, 2)` as SQL text.
     *
     * @param  literal-string  $expression
     * @return literal-string
     */
    protected static function r2(string $expression): string
    {
        return "round(({$expression})::numeric, 2)";
    }

    /**
     * Percentage a / b × 100 with 1 decimal, 0 when b is 0.
     *
     * @param  literal-string  $a
     * @param  literal-string  $b
     * @return literal-string
     */
    protected static function pctSql(string $a, string $b): string
    {
        return "CASE WHEN ({$b}) = 0 THEN 0 ELSE round((({$a}) * 100.0 / ({$b}))::numeric, 1) END";
    }
}
