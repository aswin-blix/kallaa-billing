<?php

namespace App\Support\Reports\Reports;

use App\Support\Reports\Column;
use App\Support\Reports\Report;
use App\Support\Reports\ReportFilters;
use Illuminate\Support\Facades\DB;

/** Every posted purchase with input GST, for the GST return and supplier checks. */
class PurchaseRegister extends Report
{
    public function key(): string
    {
        return 'purchase-register';
    }

    public function title(): string
    {
        return 'Purchase register';
    }

    public function description(): string
    {
        return 'Every purchase bill with the supplier invoice, input GST, total and what is still due.';
    }

    public function group(): string
    {
        return 'Purchases';
    }

    public function filters(): array
    {
        return ['dates'];
    }

    public function note(): ?string
    {
        return 'Posted purchases only; drafts and cancelled purchases are left out.';
    }

    public function columns(ReportFilters $filters): array
    {
        return $this->cols([
            Column::date('date', 'Date'),
            $this->storeColumn($filters, true),
            Column::text('number', 'Number'),
            Column::text('supplier', 'Supplier'),
            Column::text('gstin', 'GSTIN'),
            Column::text('invoice', 'Supplier invoice'),
            Column::money('taxable', 'Taxable'),
            Column::money('cgst', 'CGST'),
            Column::money('sgst', 'SGST'),
            Column::money('igst', 'IGST'),
            Column::money('other', 'Other charges'),
            Column::money('total', 'Total'),
            Column::money('returned', 'Sent back'),
            Column::money('due', 'Due'),
        ]);
    }

    public function rows(ReportFilters $filters): array
    {
        $query = DB::table('purchases as pu')
            ->join('suppliers as su', 'su.id', '=', 'pu.supplier_id')
            ->where('pu.status', 'posted')
            ->whereBetween('pu.purchase_date', [$filters->from, $filters->to])
            ->select('pu.store_id', DB::raw('pu.purchase_date as date'), 'pu.number', DB::raw('su.name as supplier'))
            ->selectRaw("coalesce(su.gstin, '') as gstin, coalesce(pu.supplier_invoice_no, '') as invoice")
            ->selectRaw('pu.taxable_amount as taxable, pu.cgst_amount as cgst, pu.sgst_amount as sgst, pu.igst_amount as igst')
            ->selectRaw('pu.other_charges as other, pu.grand_total as total, pu.returned_amount as returned')
            ->selectRaw(self::r2('pu.grand_total - pu.paid_amount - pu.returned_amount').' as due')
            ->orderBy('pu.purchase_date')
            ->orderBy('pu.number');

        $this->inStores($query, $filters, 'pu.store_id');

        return $this->fetch($query, $filters);
    }
}
