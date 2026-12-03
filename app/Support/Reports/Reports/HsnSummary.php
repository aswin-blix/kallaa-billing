<?php

namespace App\Support\Reports\Reports;

use App\Support\Reports\Column;
use App\Support\Reports\Report;
use App\Support\Reports\ReportFilters;

/** HSN-wise summary of outward supplies (GSTR-1 table 12). */
class HsnSummary extends Report
{
    public function key(): string
    {
        return 'hsn-summary';
    }

    public function title(): string
    {
        return 'HSN summary';
    }

    public function description(): string
    {
        return 'Quantity, taxable value and tax for each HSN code and rate (GSTR-1 table 12).';
    }

    public function group(): string
    {
        return 'GST';
    }

    public function note(): ?string
    {
        return 'Tax invoices only. Lines without an HSN code are grouped under "—". To file your return use GST filing, which also counts credit notes.';
    }

    public function columns(ReportFilters $filters): array
    {
        return $this->cols([
            $this->storeColumn($filters),
            Column::text('hsn', 'HSN / SAC'),
            Column::text('unit', 'Unit'),
            Column::pct('rate', 'GST %'),
            Column::qty('qty', 'Qty', false),
            Column::money('taxable', 'Taxable'),
            Column::money('cgst', 'CGST'),
            Column::money('sgst', 'SGST'),
            Column::money('igst', 'IGST'),
            Column::money('total', 'Total value'),
        ]);
    }

    public function rows(ReportFilters $filters): array
    {
        $half = 'round(i.tax_amount / 2, 2)';

        $query = self::saleLines($filters)
            ->join('products as p', 'p.id', '=', 'i.product_id')
            ->leftJoin('units as u', 'u.id', '=', 'p.unit_id')
            ->where('i.is_tax_invoice', true)
            ->selectRaw("coalesce(nullif(i.hsn, ''), '—') as hsn, coalesce(u.short_name, '') as unit, round(i.gst_rate, 2) as rate")
            ->selectRaw('round(sum(i.qty), 3) as qty')
            ->selectRaw(self::r2('sum(i.taxable_amount)').' as taxable')
            ->selectRaw(self::r2("sum(CASE WHEN i.is_interstate THEN 0 ELSE {$half} END)").' as cgst')
            ->selectRaw(self::r2("sum(CASE WHEN i.is_interstate THEN 0 ELSE i.tax_amount - {$half} END)").' as sgst')
            ->selectRaw(self::r2('sum(CASE WHEN i.is_interstate THEN i.tax_amount ELSE 0 END)').' as igst')
            ->selectRaw(self::r2('sum(i.line_total)').' as total')
            ->groupByRaw("coalesce(nullif(i.hsn, ''), '—'), u.short_name, round(i.gst_rate, 2)")
            ->orderByRaw("coalesce(nullif(i.hsn, ''), '—'), round(i.gst_rate, 2)");

        $this->splitByStore($query, $filters, 'i.store_id');

        return $this->fetch($query, $filters);
    }
}
