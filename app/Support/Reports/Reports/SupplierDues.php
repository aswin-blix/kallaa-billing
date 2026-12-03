<?php

namespace App\Support\Reports\Reports;

use App\Support\Reports\Report;
use App\Support\Reports\ReportFilters;
use Illuminate\Support\Facades\DB;

/** What the shop owes suppliers today, with ageing by purchase date. */
class SupplierDues extends Report
{
    public function key(): string
    {
        return 'supplier-dues';
    }

    public function title(): string
    {
        return 'Supplier dues';
    }

    public function description(): string
    {
        return 'What you owe each supplier today, with how old the unpaid purchases are.';
    }

    public function group(): string
    {
        return 'Purchases';
    }

    public function filters(): array
    {
        return ['by_store'];
    }

    public function note(): ?string
    {
        return 'As of today, from posted purchases that are not fully paid.';
    }

    public function columns(ReportFilters $filters): array
    {
        return CustomerDues::ageingColumns($this->storeColumn($filters), 'supplier', 'Supplier');
    }

    public function rows(ReportFilters $filters): array
    {
        $due = 'pu.grand_total - pu.paid_amount - pu.returned_amount';

        $query = DB::table('purchases as pu')
            ->join('suppliers as su', 'su.id', '=', 'pu.supplier_id')
            ->where('pu.status', 'posted')
            ->whereRaw("{$due} > 0")
            ->select(DB::raw('su.name as supplier'), DB::raw("coalesce(su.phone, '') as phone"));
        CustomerDues::ageing($query, $due, 'pu.purchase_date');
        $query->groupBy('su.id', 'su.name', 'su.phone')->orderByRaw("sum({$due}) desc");

        $this->inStores($query, $filters, 'pu.store_id');
        $this->splitByStore($query, $filters, 'pu.store_id');

        return $this->fetch($query, $filters);
    }
}
