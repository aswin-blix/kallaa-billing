<?php

namespace App\Support\Reports\Reports;

use App\Support\Reports\Column;
use App\Support\Reports\Report;
use App\Support\Reports\ReportFilters;
use Illuminate\Support\Facades\DB;

/** Output GST by rate, B2B (customer has a GSTIN) and B2C, for GSTR-1 / GSTR-3B. */
class GstSales extends Report
{
    public function key(): string
    {
        return 'gst-sales';
    }

    public function title(): string
    {
        return 'GST on sales';
    }

    public function description(): string
    {
        return 'Taxable value and CGST, SGST, IGST by rate, split into B2B and B2C, for your GST return.';
    }

    public function group(): string
    {
        return 'GST';
    }

    public function note(): ?string
    {
        return 'Tax invoices only (bills of supply carry no GST). Cancelled bills are left out. To file your return use GST filing, which also counts credit notes.';
    }

    public function columns(ReportFilters $filters): array
    {
        return $this->cols([
            $this->storeColumn($filters),
            Column::text('type', 'Type'),
            Column::pct('rate', 'GST %'),
            Column::int('bills', 'Bills', false),
            Column::money('taxable', 'Taxable'),
            Column::money('cgst', 'CGST'),
            Column::money('sgst', 'SGST'),
            Column::money('igst', 'IGST'),
            Column::money('total', 'Invoice value'),
        ]);
    }

    public function rows(ReportFilters $filters): array
    {
        $type = "CASE WHEN coalesce(s.customer_gstin, '') <> '' THEN 'B2B' ELSE 'B2C' END";
        $half = 'round(i.tax_amount / 2, 2)';

        $query = DB::table('sale_items as i')
            ->join('sales as s', 's.id', '=', 'i.sale_id')
            ->where('s.status', 'completed')
            ->where('s.is_tax_invoice', true)
            ->whereBetween('s.sale_date', [$filters->from, $filters->to])
            ->selectRaw("{$type} as type, round(i.gst_rate, 2) as rate")
            ->selectRaw('count(distinct s.id) as bills')
            ->selectRaw(self::r2('sum(i.taxable_amount)').' as taxable')
            ->selectRaw(self::r2("sum(CASE WHEN s.is_interstate THEN 0 ELSE {$half} END)").' as cgst')
            ->selectRaw(self::r2("sum(CASE WHEN s.is_interstate THEN 0 ELSE i.tax_amount - {$half} END)").' as sgst')
            ->selectRaw(self::r2('sum(CASE WHEN s.is_interstate THEN i.tax_amount ELSE 0 END)').' as igst')
            ->selectRaw(self::r2('sum(i.line_total)').' as total')
            ->groupByRaw("{$type}, round(i.gst_rate, 2)")
            ->orderByRaw("{$type}, round(i.gst_rate, 2)");

        $this->inStores($query, $filters, 's.store_id');
        $this->splitByStore($query, $filters, 's.store_id');

        return $this->fetch($query, $filters);
    }
}
