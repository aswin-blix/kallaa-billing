<?php

namespace App\Support\Reports\Reports;

use App\Support\Reports\Column;
use App\Support\Reports\Report;
use App\Support\Reports\ReportFilters;
use Illuminate\Support\Facades\DB;

/** Money received each day by payment mode: at the counter and against credit. */
class Collections extends Report
{
    public function key(): string
    {
        return 'collections';
    }

    public function title(): string
    {
        return 'Collections by payment mode';
    }

    public function description(): string
    {
        return 'Money received each day in cash, UPI, card and others, at the counter and against credit.';
    }

    public function group(): string
    {
        return 'Sales';
    }

    public function note(): ?string
    {
        return 'Counter payments of cancelled bills are left out.';
    }

    public function columns(ReportFilters $filters): array
    {
        return $this->cols([
            Column::date('date', 'Date'),
            $this->storeColumn($filters),
            Column::money('cash', 'Cash'),
            Column::money('upi', 'UPI'),
            Column::money('card', 'Card'),
            Column::money('other', 'Bank / other'),
            Column::money('total', 'Total'),
            Column::money('credit_received', 'Of which credit received'),
        ]);
    }

    public function rows(ReportFilters $filters): array
    {
        $counter = DB::table('sale_payments as sp')
            ->join('sales as s', 's.id', '=', 'sp.sale_id')
            ->where('s.status', 'completed')
            ->whereNull('sp.receipt_id')
            ->whereIn('sp.store_id', $filters->storeIds)
            ->whereBetween('sp.paid_on', [$filters->from, $filters->to])
            ->selectRaw('sp.store_id, sp.paid_on as day, sp.kind, sp.amount, false as is_receipt');

        $receipts = DB::table('receipts as r')
            ->leftJoin('payment_methods as pm', 'pm.id', '=', 'r.payment_method_id')
            ->whereIn('r.store_id', $filters->storeIds)
            ->whereNull('r.cancelled_at')
            ->whereBetween('r.received_on', [$filters->from, $filters->to])
            ->selectRaw("r.store_id, r.received_on as day, coalesce(pm.kind, 'other') as kind, r.amount, true as is_receipt");

        $query = DB::query()
            ->fromSub($counter->unionAll($receipts), 'm')
            ->select(DB::raw('m.day as date'))
            ->selectRaw(self::r2("coalesce(sum(amount) filter (where kind = 'cash'), 0)").' as cash')
            ->selectRaw(self::r2("coalesce(sum(amount) filter (where kind = 'upi'), 0)").' as upi')
            ->selectRaw(self::r2("coalesce(sum(amount) filter (where kind = 'card'), 0)").' as card')
            ->selectRaw(self::r2("coalesce(sum(amount) filter (where kind not in ('cash', 'upi', 'card')), 0)").' as other')
            ->selectRaw(self::r2('sum(amount)').' as total')
            ->selectRaw(self::r2('coalesce(sum(amount) filter (where is_receipt), 0)').' as credit_received')
            ->groupBy('m.day')
            ->orderBy('m.day');

        $this->splitByStore($query, $filters, 'm.store_id');

        return $this->fetch($query, $filters);
    }
}
