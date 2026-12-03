<?php

namespace App\Support\Reports\Reports;

use App\Support\Reports\Column;
use App\Support\Reports\Report;
use App\Support\Reports\ReportFilters;
use Illuminate\Support\Facades\DB;

/** Every bill in the period, one line each. */
class SalesRegister extends Report
{
    public function key(): string
    {
        return 'sales-register';
    }

    public function title(): string
    {
        return 'Bill-wise sales';
    }

    public function description(): string
    {
        return 'Every bill with its customer, tax, total and what is still due.';
    }

    public function group(): string
    {
        return 'Sales';
    }

    public function filters(): array
    {
        return ['dates'];
    }

    public function note(): ?string
    {
        return 'Cancelled bills are left out. Open Bills to see them.';
    }

    public function columns(ReportFilters $filters): array
    {
        return $this->cols([
            Column::date('date', 'Date'),
            $this->storeColumn($filters, true),
            Column::text('number', 'Bill no.'),
            Column::text('customer', 'Customer'),
            Column::text('gstin', 'GSTIN'),
            Column::int('items', 'Items'),
            Column::money('taxable', 'Taxable'),
            Column::money('tax', 'GST'),
            Column::money('total', 'Total'),
            Column::money('returned', 'Returned'),
            Column::money('paid', 'Paid'),
            Column::money('due', 'Due'),
        ]);
    }

    public function rows(ReportFilters $filters): array
    {
        $query = DB::table('sales as s')
            ->leftJoin('customers as c', 'c.id', '=', 's.customer_id')
            ->where('s.status', 'completed')
            ->whereBetween('s.sale_date', [$filters->from, $filters->to])
            ->select('s.store_id', DB::raw('s.sale_date as date'), 's.number')
            ->selectRaw("coalesce(c.name, s.customer_name, '') as customer")
            ->selectRaw("coalesce(s.customer_gstin, '') as gstin")
            ->selectRaw('s.item_count as items, s.taxable_amount as taxable')
            ->selectRaw(self::r2('s.cgst_amount + s.sgst_amount + s.igst_amount').' as tax')
            ->selectRaw('s.grand_total as total, s.returned_amount as returned, s.paid_amount as paid')
            ->selectRaw(self::r2('s.grand_total - s.paid_amount - s.returned_amount').' as due')
            ->orderBy('s.sold_at');

        $this->inStores($query, $filters, 's.store_id');

        return $this->fetch($query, $filters);
    }
}
