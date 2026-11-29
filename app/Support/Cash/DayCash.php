<?php

namespace App\Support\Cash;

use App\Models\DayClosing;
use App\Support\Stock\StockLedger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The cash that should be in one store's drawer at the end of a day (Asia/Kolkata dates):
 *
 *   opening float (left by the previous closing)
 *   + cash taken on bills that day            (sale payments, change already taken out)
 *   + cash received against credit that day   (Receive)
 *   − cash given back for bills cancelled that day
 *   − cash expenses that day                  (not cancelled)
 *   − cash paid to suppliers that day
 *   = expected cash
 *
 * The summary also shows the day's sales by payment kind, bill counts and credit given.
 */
class DayCash
{
    private const LOCAL_DATE = "(%s AT TIME ZONE 'Asia/Kolkata')::date";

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

        $opening = DayClosing::query()
            ->where('store_id', $storeId)
            ->where('closing_date', '<', $date)
            ->latest('closing_date')
            ->value('closing_float');

        $cashSales = $this->sum(DB::table('sale_payments')
            ->where('store_id', $storeId)->whereNull('receipt_id')->where('kind', 'cash')->where('paid_on', $date));

        $cashReceived = $this->sum(DB::table('receipts')
            ->join('payment_methods as pm', 'pm.id', '=', 'receipts.payment_method_id')
            ->where('receipts.store_id', $storeId)->where('pm.kind', 'cash')->where('receipts.received_on', $date), 'receipts.amount');

        // Cash paid on bills cancelled that day (at billing or later through Receive) goes back out.
        $cashRefunds = $this->sum(DB::table('sale_payments as sp')
            ->join('sales as s', 's.id', '=', 'sp.sale_id')
            ->where('s.store_id', $storeId)->where('s.status', 'cancelled')->where('sp.kind', 'cash')
            ->whereRaw(sprintf(self::LOCAL_DATE, 's.cancelled_at').' = ?', [$date]), 'sp.amount');

        $cashExpenses = $this->sum(DB::table('expenses')
            ->join('payment_methods as pm', 'pm.id', '=', 'expenses.payment_method_id')
            ->where('expenses.store_id', $storeId)->where('pm.kind', 'cash')->whereNull('expenses.cancelled_at')
            ->where('expenses.spent_on', $date), 'expenses.amount');

        $cashSuppliers = $this->sum(DB::table('purchase_payments')
            ->join('payment_methods as pm', 'pm.id', '=', 'purchase_payments.payment_method_id')
            ->where('purchase_payments.store_id', $storeId)->where('pm.kind', 'cash')
            ->where('purchase_payments.paid_on', $date), 'purchase_payments.amount');

        $openingCash = StockLedger::dec($opening, 2);
        $expected = bcsub(bcsub(bcsub(bcadd(bcadd($openingCash, $cashSales, 2), $cashReceived, 2), $cashRefunds, 2), $cashExpenses, 2), $cashSuppliers, 2);

        return [
            'opening_cash' => $openingCash,
            'cash_sales' => $cashSales,
            'cash_received' => $cashReceived,
            'cash_refunds' => $cashRefunds,
            'cash_expenses' => $cashExpenses,
            'cash_supplier_payments' => $cashSuppliers,
            'expected_cash' => $expected,
            'summary' => $this->summary($storeId, $date),
        ];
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
            ->where('receipts.store_id', $storeId)->where('receipts.received_on', $date)
            ->groupBy('pm.kind')
            ->selectRaw("coalesce(pm.kind, 'other') as kind, sum(receipts.amount) as total")
            ->pluck('total', 'kind')
            ->map(fn ($v) => StockLedger::dec((string) $v, 2))
            ->all();

        return [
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
