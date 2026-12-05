<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\DayClosing;
use App\Models\StockTransfer;
use App\Models\Store;
use App\Support\Business\BusinessType;
use App\Support\Cash\DayCash;
use App\Support\Stock\StockLedger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Home page. Everyone sees their store and licence; people with `reports.view` also see
 * today's figures, a 14-day sales trend, best sellers, what needs attention and,
 * for owners of several stores, how each store is doing today.
 */
class DashboardController extends Controller
{
    public const TREND_DAYS = 14;

    public function __construct(
        private readonly TenantContext $context,
        private readonly DayCash $cash,
    ) {}

    public function __invoke(Request $request): Response
    {
        $storeId = $this->context->currentStoreId();
        $user = $request->user();

        $stats = $storeId && $user?->can('reports.view') ? [
            'today' => $this->day($storeId, now()->toDateString()),
            'yesterday' => $this->day($storeId, now()->subDay()->toDateString()),
            'month' => $this->period($storeId, now()->startOfMonth()->toDateString(), now()->toDateString()),
            'trend' => $this->trend($storeId),
            'topItems' => $this->topItems($storeId),
            'paymentMix' => $this->paymentMix($storeId),
            'attention' => $this->attention($storeId, (bool) $user->can('cash.manage')),
            'stores' => $this->stores(),
        ] : null;

        return Inertia::render('Dashboard', [
            'stats' => $stats,
            // The owner is asked once what kind of business this is.
            'businessTypeOptions' => $user?->can('settings.store')
                && Account::query()->whereKey($this->context->accountId())->value('business_type') === null
                ? BusinessType::options()
                : null,
            'storeLoginCode' => $storeId && $user?->can('staff.manage')
                ? Store::query()->whereKey($storeId)->value('login_code')
                : null,
        ]);
    }

    /** @return array{sales: numeric-string, bills: int, profit: numeric-string, average: numeric-string} */
    private function day(string $storeId, string $date): array
    {
        return $this->period($storeId, $date, $date);
    }

    /** @return array{sales: numeric-string, bills: int, profit: numeric-string, average: numeric-string} */
    private function period(string $storeId, string $from, string $to): array
    {
        $row = DB::table('sales')
            ->where('store_id', $storeId)
            ->where('status', 'completed')
            ->whereBetween('sale_date', [$from, $to])
            ->selectRaw('count(*) as bills, coalesce(sum(grand_total), 0) as sales, coalesce(sum(taxable_amount - cost_amount), 0) as profit')
            ->first();

        $bills = (int) ($row->bills ?? 0);
        $sales = StockLedger::dec($row->sales ?? null, 2);

        return [
            'sales' => $sales,
            'bills' => $bills,
            'profit' => StockLedger::dec($row->profit ?? null, 2),
            'average' => $bills > 0 ? bcdiv($sales, (string) $bills, 2) : '0.00',
        ];
    }

    /** @return list<array{date: string, sales: string, bills: int}> Every day, zero when nothing sold. */
    private function trend(string $storeId): array
    {
        $from = now()->subDays(self::TREND_DAYS - 1)->toDateString();
        $rows = DB::table('sales')
            ->where('store_id', $storeId)
            ->where('status', 'completed')
            ->whereBetween('sale_date', [$from, now()->toDateString()])
            ->groupBy('sale_date')
            ->selectRaw('sale_date, sum(grand_total) as sales, count(*) as bills')
            ->get()
            ->keyBy(fn (object $r) => substr((string) $r->sale_date, 0, 10));

        $days = [];
        for ($d = Carbon::parse($from); $d->lte(now()); $d->addDay()) {
            $key = $d->toDateString();
            $row = $rows->get($key);
            $days[] = [
                'date' => $key,
                'sales' => StockLedger::dec($row->sales ?? null, 2),
                'bills' => (int) ($row->bills ?? 0),
            ];
        }

        return $days;
    }

    /** @return list<array{name: string, qty: string, unit: string, sales: string}> Best sellers of the last 7 days. */
    private function topItems(string $storeId): array
    {
        return array_values(DB::table('sale_items as i')
            ->join('sales as s', 's.id', '=', 'i.sale_id')
            ->join('products as p', 'p.id', '=', 'i.product_id')
            ->leftJoin('units as u', 'u.id', '=', 'p.unit_id')
            ->where('s.store_id', $storeId)
            ->where('s.status', 'completed')
            ->where('s.sale_date', '>=', now()->subDays(6)->toDateString())
            ->groupBy('p.id', 'p.name', 'u.short_name')
            ->selectRaw("p.name, round(sum(i.qty), 3) as qty, coalesce(u.short_name, '') as unit, round(sum(i.line_total), 2) as sales")
            ->orderByRaw('sum(i.line_total) desc')
            ->limit(5)
            ->get()
            ->map(fn (object $r) => ['name' => (string) $r->name, 'qty' => (string) $r->qty, 'unit' => (string) $r->unit, 'sales' => (string) $r->sales])
            ->all());
    }

    /** @return array<string, string> Today's counter payments by kind, plus credit given. */
    private function paymentMix(string $storeId): array
    {
        $kinds = DB::table('sale_payments as sp')
            ->join('sales as s', 's.id', '=', 'sp.sale_id')
            ->where('s.store_id', $storeId)
            ->where('s.status', 'completed')
            ->whereNull('sp.receipt_id')
            ->where('s.sale_date', now()->toDateString())
            ->groupBy('sp.kind')
            ->selectRaw('sp.kind, sum(sp.amount) as total')
            ->pluck('total', 'kind')
            ->map(fn ($v) => StockLedger::dec((string) $v, 2))
            ->all();

        $today = $this->day($storeId, now()->toDateString());
        $paid = array_reduce($kinds, fn (string $sum, string $v) => bcadd($sum, $v, 2), '0.00');
        $credit = bcsub($today['sales'], $paid, 2);
        if (bccomp($credit, '0', 2) > 0) {
            $kinds['credit'] = $credit;
        }

        return $kinds;
    }

    private const LICENCE_REMINDER_DAYS = 60;

    /** @return array<string, mixed> Things that need someone today. */
    private function attention(string $storeId, bool $canCash): array
    {
        $minStock = 'coalesce(sp.min_stock, p.min_stock)';
        $stock = DB::table('products as p')
            ->leftJoin('product_stocks as ps', fn ($j) => $j->on('ps.product_id', '=', 'p.id')->where('ps.store_id', '=', $storeId))
            ->leftJoin('store_products as sp', fn ($j) => $j->on('sp.product_id', '=', 'p.id')->where('sp.store_id', '=', $storeId))
            ->where('p.is_active', true)
            ->where('p.track_stock', true)
            ->selectRaw('count(*) filter (where coalesce(ps.qty, 0) <= 0) as out_count')
            ->selectRaw("count(*) filter (where coalesce(ps.qty, 0) > 0 and {$minStock} > 0 and coalesce(ps.qty, 0) <= {$minStock}) as low_count")
            ->first();

        // Only unpaid documents are read (partial indexes from 2026_11_30_000200), not every bill ever made.
        // customers.due_amount can't be used: it is account-wide and includes opening dues; this is per store.
        $customerDue = DB::table('sales')->where('store_id', $storeId)->where('status', 'completed')
            ->whereColumn('paid_amount', '<', 'grand_total')->whereRaw('grand_total - paid_amount - returned_amount > 0')->sum(DB::raw('grand_total - paid_amount - returned_amount'));
        $supplierDue = DB::table('purchases')->where('store_id', $storeId)->where('status', 'posted')
            ->whereColumn('paid_amount', '<', 'grand_total')->whereRaw('grand_total - paid_amount - returned_amount > 0')->sum(DB::raw('grand_total - paid_amount - returned_amount'));

        $today = now()->toDateString();
        $closedToday = DayClosing::query()->where('store_id', $storeId)->whereDate('closing_date', $today)->exists();

        $expiry = StockExpiryController::summary($storeId, $today);

        // The drug licence: say so from 60 days before it runs out (Phase 12G).
        $licenceUntil = Store::query()->whereKey($storeId)->value('drug_licence_valid_until');
        $licenceUntil = $licenceUntil === null ? null : Carbon::parse($licenceUntil)->toDateString();
        $licenceDue = $licenceUntil !== null && $licenceUntil <= now()->addDays(self::LICENCE_REMINDER_DAYS)->toDateString();

        return [
            'outOfStock' => (int) ($stock->out_count ?? 0),
            'expiredBatches' => $expiry['expired']['count'],
            'expiringBatches' => $expiry['within30']['count'],
            'drugLicence' => $licenceDue ? ['until' => $licenceUntil, 'expired' => $licenceUntil < $today] : null,
            'lowStock' => (int) ($stock->low_count ?? 0),
            'customerDue' => StockLedger::dec((string) $customerDue, 2),
            'supplierDue' => StockLedger::dec((string) $supplierDue, 2),
            'transfersWaiting' => StockTransfer::query()->where('to_store_id', $storeId)->where('status', StockTransfer::IN_TRANSIT)->count(),
            'expectedCash' => $canCash && ! $closedToday ? $this->cash->figures($today)['expected_cash'] : null,
            'dayClosed' => $closedToday,
        ];
    }

    /** @return list<array{id: string, name: string, today: string, bills: int, month: string}> Only for logins with several stores. */
    private function stores(): array
    {
        $ids = $this->context->storeIds();
        if (count($ids) < 2) {
            return [];
        }

        $today = now()->toDateString();
        $figures = DB::table('sales')
            ->whereIn('store_id', $ids)
            ->where('status', 'completed')
            ->whereBetween('sale_date', [now()->startOfMonth()->toDateString(), $today])
            ->groupBy('store_id')
            ->selectRaw('store_id')
            ->selectRaw('coalesce(sum(grand_total) filter (where sale_date = ?), 0) as today', [$today])
            ->selectRaw('count(*) filter (where sale_date = ?) as bills', [$today])
            ->selectRaw('sum(grand_total) as month')
            ->get()
            ->keyBy('store_id');

        return array_values(Store::query()->whereIn('id', $ids)->orderBy('name')->get(['id', 'name'])
            ->map(function (Store $s) use ($figures): array {
                $row = $figures->get($s->id);

                return [
                    'id' => $s->id,
                    'name' => $s->name,
                    'today' => StockLedger::dec($row->today ?? null, 2),
                    'bills' => (int) ($row->bills ?? 0),
                    'month' => StockLedger::dec($row->month ?? null, 2),
                ];
            })->all());
    }
}
