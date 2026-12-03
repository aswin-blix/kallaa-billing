<?php

namespace App\Support\Reports\Reports;

use App\Support\Reports\Column;
use App\Support\Reports\Report;
use App\Support\Reports\ReportFilters;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Who owes money today, and for how long (ageing by bill date). */
class CustomerDues extends Report
{
    public function key(): string
    {
        return 'customer-dues';
    }

    public function title(): string
    {
        return 'Customer dues';
    }

    public function description(): string
    {
        return 'Customers who owe money today, with how old the unpaid bills are.';
    }

    public function group(): string
    {
        return 'Accounts';
    }

    public function filters(): array
    {
        return ['by_store'];
    }

    public function note(): ?string
    {
        return 'As of today, from unpaid credit bills. Customer opening balances are not included.';
    }

    public function columns(ReportFilters $filters): array
    {
        return self::ageingColumns($this->storeColumn($filters), 'customer', 'Customer');
    }

    public function rows(ReportFilters $filters): array
    {
        $due = 's.grand_total - s.paid_amount - s.returned_amount';

        $query = DB::table('sales as s')
            ->join('customers as c', 'c.id', '=', 's.customer_id')
            ->where('s.status', 'completed')
            ->whereRaw("{$due} > 0")
            ->select(DB::raw('c.name as customer'), DB::raw("coalesce(c.phone, '') as phone"));
        self::ageing($query, $due, 's.sale_date');
        $query->groupBy('c.id', 'c.name', 'c.phone')->orderByRaw("sum({$due}) desc");

        $this->inStores($query, $filters, 's.store_id');
        $this->splitByStore($query, $filters, 's.store_id');

        return $this->fetch($query, $filters);
    }

    /**
     * Shared by customer and supplier dues.
     *
     * @return list<Column>
     */
    public static function ageingColumns(?Column $store, string $key, string $label): array
    {
        return array_values(array_filter([
            $store,
            Column::text($key, $label),
            Column::text('phone', 'Phone'),
            Column::int('bills', 'Bills'),
            Column::date('oldest', 'Oldest bill'),
            Column::money('days_0_30', '0–30 days'),
            Column::money('days_31_60', '31–60 days'),
            Column::money('days_61_90', '61–90 days'),
            Column::money('days_90', 'Over 90 days'),
            Column::money('due', 'Total due'),
        ]));
    }

    /**
     * @param  literal-string  $due
     * @param  literal-string  $date
     */
    public static function ageing(Builder $query, string $due, string $date): void
    {
        $age = "(current_date - {$date})";
        $query
            ->selectRaw('count(*) as bills')
            ->selectRaw("min({$date}) as oldest")
            ->selectRaw(self::r2("coalesce(sum({$due}) filter (where {$age} <= 30), 0)").' as days_0_30')
            ->selectRaw(self::r2("coalesce(sum({$due}) filter (where {$age} between 31 and 60), 0)").' as days_31_60')
            ->selectRaw(self::r2("coalesce(sum({$due}) filter (where {$age} between 61 and 90), 0)").' as days_61_90')
            ->selectRaw(self::r2("coalesce(sum({$due}) filter (where {$age} > 90), 0)").' as days_90')
            ->selectRaw(self::r2("sum({$due})").' as due');
    }
}
