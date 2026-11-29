<?php

namespace App\Support\Reports\Reports;

use App\Support\Reports\Column;
use App\Support\Reports\Report;
use App\Support\Reports\ReportFilters;
use Illuminate\Support\Facades\DB;

/** Day by day: bills, discount, tax, net sales and how they were paid. */
class SalesSummary extends Report
{
    public function key(): string
    {
        return 'sales-summary';
    }

    public function title(): string
    {
        return 'Sales summary';
    }

    public function description(): string
    {
        return 'Day by day: bills, discounts, tax, net sales and how customers paid.';
    }

    public function group(): string
    {
        return 'Sales';
    }

    public function note(): ?string
    {
        return 'Cancelled bills are left out. Credit = the part of the bill not paid at the counter.';
    }

    public function columns(ReportFilters $filters): array
    {
        return $this->cols([
            Column::date('date', 'Date'),
            $this->storeColumn($filters),
            Column::int('bills', 'Bills'),
            Column::money('gross', 'Gross'),
            Column::money('discount', 'Discount'),
            Column::money('taxable', 'Taxable'),
            Column::money('tax', 'GST'),
            Column::money('net', 'Net sales'),
            Column::money('cash', 'Cash'),
            Column::money('upi', 'UPI'),
            Column::money('card', 'Card'),
            Column::money('other', 'Other'),
            Column::money('credit', 'Credit'),
        ]);
    }

    public function rows(ReportFilters $filters): array
    {
        $paid = DB::table('sale_payments')
            ->whereNull('receipt_id')
            ->groupBy('sale_id')
            ->select('sale_id')
            ->selectRaw("sum(amount) filter (where kind = 'cash') as cash")
            ->selectRaw("sum(amount) filter (where kind = 'upi') as upi")
            ->selectRaw("sum(amount) filter (where kind = 'card') as card")
            ->selectRaw("sum(amount) filter (where kind not in ('cash', 'upi', 'card')) as other")
            ->selectRaw('sum(amount) as total');

        $query = DB::table('sales as s')
            ->leftJoinSub($paid, 'p', 'p.sale_id', '=', 's.id')
            ->where('s.status', 'completed')
            ->whereBetween('s.sale_date', [$filters->from, $filters->to])
            ->select(DB::raw('s.sale_date as date'))
            ->selectRaw('count(*) as bills')
            ->selectRaw(self::r2('sum(s.gross_amount)').' as gross')
            ->selectRaw(self::r2('sum(s.line_discount + s.bill_discount)').' as discount')
            ->selectRaw(self::r2('sum(s.taxable_amount)').' as taxable')
            ->selectRaw(self::r2('sum(s.cgst_amount + s.sgst_amount + s.igst_amount)').' as tax')
            ->selectRaw(self::r2('sum(s.grand_total)').' as net')
            ->selectRaw(self::r2('coalesce(sum(p.cash), 0)').' as cash')
            ->selectRaw(self::r2('coalesce(sum(p.upi), 0)').' as upi')
            ->selectRaw(self::r2('coalesce(sum(p.card), 0)').' as card')
            ->selectRaw(self::r2('coalesce(sum(p.other), 0)').' as other')
            ->selectRaw(self::r2('sum(s.grand_total) - coalesce(sum(p.total), 0)').' as credit')
            ->groupBy('s.sale_date')
            ->orderBy('s.sale_date');

        $this->inStores($query, $filters, 's.store_id');
        $this->splitByStore($query, $filters, 's.store_id');

        return $this->fetch($query, $filters);
    }
}
