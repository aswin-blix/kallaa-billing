<?php

namespace App\Support\Cash;

use App\Models\DayClosing;
use App\Support\BusinessTime;
use App\Support\Stock\StockLedger;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The cash that should be in one store's drawer at the end of a day (Asia/Kolkata dates):
 *
 *   opening float (left by the previous closing)
 *   + net cash of any days nobody closed since then (still in the drawer)
 *   + cash taken on bills that day            (sale payments, change already taken out)
 *   + cash received against credit that day   (Receive)
 *   − cash given back for bills cancelled that day, and paid back on items returned that day
 *   − cash expenses that day                  (not cancelled)
 *   − cash paid to suppliers that day (less cash suppliers paid back for goods sent back)
 *   = expected cash
 *
 * The summary also shows the day's sales by payment kind, bill counts and credit given.
 */
class DayCash
{
    private const LOCAL_DATE = BusinessTime::SQL_LOCAL_DATE;

    public function __construct(private readonly TenantContext $context) {}

    /**
     * @return array{
     *     opening_cash: numeric-string, cash_sales: numeric-string, cash_received: numeric-string,
     *     cash_refunds: numeric-string, cash_expenses: numeric-string, cash_supplier_payments: numeric-string,
     *     expected_cash: numeric-string, summary: array<string, mixed>
     * }
     */
    public function figures(string $date): array
    {
        $storeId = $this->context->requireCurrentStoreId();

        $previous = DayClosing::query()
            ->where('store_id', $storeId)
            ->where('closing_date', '<', $date)
            ->latest('closing_date')
            ->first(['closing_date', 'closing_float']);

        $day = $this->cashBetween($storeId, $date, $date);

        // Days nobody closed since the last closing: their cash is still in the drawer.
        $float = StockLedger::dec($previous?->closing_float, 2);
        $carried = null;
        if ($previous !== null) {
            $from = $previous->closing_date->addDay()->toDateString();
            $to = CarbonImmutable::parse($date)->subDay()->toDateString();
            if ($from <= $to) {
                $carried = ['from' => $from, 'to' => $to, 'float' => $float, 'cash' => $this->cashBetween($storeId, $from, $to)['net']];
            }
        }

        $openingCash = $carried === null ? $float : bcadd($float, $carried['cash'], 2);
        $expected = bcadd($openingCash, $day['net'], 2);

        return [
            'opening_cash' => $openingCash,
            'cash_sales' => $day['sales'],
            'cash_received' => $day['received'],
            'cash_refunds' => $day['refunds'],
            'cash_expenses' => $day['expenses'],
            'cash_supplier_payments' => $day['suppliers'],
            'expected_cash' => $expected,
            'summary' => [...$this->summary($storeId, $date), 'carried' => $carried],
        ];
    }

    /**
     * Cash in and out of the drawer over a range of days (inclusive).
     *
     * @return array{sales: numeric-string, received: numeric-string, refunds: numeric-string, expenses: numeric-string, suppliers: numeric-string, net: numeric-string}
     */
    private function cashBetween(string $storeId, string $from, string $to): array
    {
        $range = [$from, $to];

        $sales = $this->sum(DB::table('sale_payments')
            ->where('store_id', $storeId)->whereNull('receipt_id')->where('kind', 'cash')->whereBetween('paid_on', $range));

        $received = $this->sum(DB::table('receipts')
            ->join('payment_methods as pm', 'pm.id', '=', 'receipts.payment_method_id')
            ->where('receipts.store_id', $storeId)->where('pm.kind', 'cash')->whereNull('receipts.cancelled_at')->whereBetween('receipts.received_on', $range), 'receipts.amount');

        // Cash paid on bills cancelled in the range (at billing or later through Receive) goes back out.
        $refunds = $this->sum(DB::table('sale_payments as sp')
            ->join('sales as s', 's.id', '=', 'sp.sale_id')
            ->where('s.store_id', $storeId)->where('s.status', 'cancelled')->where('sp.kind', 'cash')
            ->whereRaw(sprintf(self::LOCAL_DATE, 's.cancelled_at').' between ? and ?', $range), 'sp.amount');
        // Cash paid back on items returned (Phase 12D).
        $refunds = bcadd($refunds, $this->sum(DB::table('sale_returns')
            ->where('store_id', $storeId)->where('refund_kind', 'cash')->whereBetween('return_date', $range), 'refund_amount'), 2);

        $expenses = $this->sum(DB::table('expenses')
            ->join('payment_methods as pm', 'pm.id', '=', 'expenses.payment_method_id')
            ->where('expenses.store_id', $storeId)->where('pm.kind', 'cash')->whereNull('expenses.cancelled_at')
            ->whereBetween('expenses.spent_on', $range), 'expenses.amount');

        $suppliers = $this->sum(DB::table('purchase_payments')
            ->join('payment_methods as pm', 'pm.id', '=', 'purchase_payments.payment_method_id')
            ->where('purchase_payments.store_id', $storeId)->where('pm.kind', 'cash')
            ->whereBetween('purchase_payments.paid_on', $range), 'purchase_payments.amount');
        // Cash a supplier paid back for goods sent back (Phase 12D).
        $suppliers = bcsub($suppliers, $this->sum(DB::table('purchase_returns')
            ->where('store_id', $storeId)->where('refund_kind', 'cash')->whereBetween('return_date', $range), 'refund_amount'), 2);

        $net = bcsub(bcsub(bcsub(bcadd($sales, $received, 2), $refunds, 2), $expenses, 2), $suppliers, 2);

        return compact('sales', 'received', 'refunds', 'expenses', 'suppliers', 'net');
    }

    /** @return array<string, mixed> */
    private function summary(string $storeId, string $date): array
    {
        $soldOn = sprintf(self::LOCAL_DATE, 'sold_at').' = ?';

        $bills = DB::table('sales')
            ->where('store_id', $storeId)
            ->whereRaw($soldOn, [$date])
            ->selectRaw("count(*) filter (where status = 'completed') as bills")
            ->selectRaw("count(*) filter (where status = 'cancelled') as cancelled")
            ->selectRaw("coalesce(sum(grand_total) filter (where status = 'completed'), 0) as sales")
            ->first();

        $byKind = DB::table('sale_payments as sp')
            ->join('sales as s', 's.id', '=', 'sp.sale_id')
            ->where('s.store_id', $storeId)->where('s.status', 'completed')->whereNull('sp.receipt_id')
            ->whereRaw(sprintf(self::LOCAL_DATE, 's.sold_at').' = ?', [$date])
            ->groupBy('sp.kind')
            ->orderBy('sp.kind')
            ->selectRaw('sp.kind, sum(sp.amount) as total')
            ->pluck('total', 'kind')
            ->map(fn ($v) => StockLedger::dec((string) $v, 2))
            ->all();

        $sales = StockLedger::dec((string) ($bills->sales ?? 0), 2);
        $paidAtCounter = array_reduce($byKind, fn (string $sum, string $v) => bcadd($sum, $v, 2), '0.00');

        $receipts = DB::table('receipts')
            ->leftJoin('payment_methods as pm', 'pm.id', '=', 'receipts.payment_method_id')
            ->where('receipts.store_id', $storeId)->whereNull('receipts.cancelled_at')->where('receipts.received_on', $date)
            ->groupBy('pm.kind')
            ->selectRaw("coalesce(pm.kind, 'other') as kind, sum(receipts.amount) as total")
            ->pluck('total', 'kind')
            ->map(fn ($v) => StockLedger::dec((string) $v, 2))
            ->all();

        $returns = DB::table('sale_returns')->where('store_id', $storeId)->where('return_date', $date)
            ->selectRaw('count(*) as n, coalesce(sum(grand_total), 0) as total')->first();

        return [
            'returns' => (int) ($returns->n ?? 0),
            'returns_total' => StockLedger::dec((string) ($returns->total ?? 0), 2),
            'bills' => (int) ($bills->bills ?? 0),
            'cancelled_bills' => (int) ($bills->cancelled ?? 0),
            'sales' => $sales,
            'sales_by_kind' => $byKind,
            'credit_given' => bcsub($sales, $paidAtCounter, 2),
            'received_by_kind' => $receipts,
        ];
    }

    /** @return numeric-string */
    private function sum(Builder $query, string $column = 'amount'): string
    {
        return StockLedger::dec((string) $query->sum($column), 2);
    }
}
