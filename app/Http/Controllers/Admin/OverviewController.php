<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Licence;
use App\Models\PlatformAuditLog;
use App\Models\Store;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Admin home: what needs attention (licences expiring or expired), how much each store is used
 * (bill counts and last activity only, never money), and the latest admin actions.
 */
class OverviewController extends Controller
{
    public const EXPIRING_DAYS = 14;

    public function __invoke(): Response
    {
        $today = now()->toDateString();

        $licences = Licence::query()
            ->with(['store:id,account_id,name,login_code', 'store.account:id,name'])
            ->where(fn ($q) => $q->where('expires_on', '<=', now()->addDays(self::EXPIRING_DAYS)->toDateString())->orWhere('status', 'suspended'))
            ->orderBy('expires_on')
            ->get()
            ->map(fn (Licence $l) => [
                'id' => $l->id,
                'store_id' => $l->store_id,
                'store' => $l->store?->name,
                'login_code' => $l->store?->login_code,
                'account' => $l->store?->account?->name,
                'account_id' => $l->account_id,
                'expires_on' => $l->expires_on->toDateString(),
                'days_left' => $l->daysLeft(),
                'status' => $l->status,
            ]);

        $usage = DB::table('stores as st')
            ->join('accounts as a', 'a.id', '=', 'st.account_id')
            ->leftJoin('licences as l', 'l.store_id', '=', 'st.id')
            ->leftJoinSub(
                DB::table('sales')->where('status', 'completed')->where('sale_date', '>=', now()->subDays(29)->toDateString())
                    ->groupBy('store_id')->selectRaw('store_id, count(*) as bills'),
                'b', 'b.store_id', '=', 'st.id',
            )
            ->leftJoinSub(DB::table('sales')->groupBy('store_id')->selectRaw('store_id, max(sold_at) as last_bill_at'), 'lb', 'lb.store_id', '=', 'st.id')
            ->leftJoinSub(
                DB::table('devices')->where('status', 'approved')->groupBy('store_id')->selectRaw('store_id, count(*) as counters'),
                'd', 'd.store_id', '=', 'st.id',
            )
            ->select('st.id', 'st.name', 'st.login_code', 'st.is_active', 'a.id as account_id', 'a.name as account', 'a.status as account_status')
            ->selectRaw('coalesce(b.bills, 0) as bills_30d, lb.last_bill_at, coalesce(d.counters, 0) as counters, l.max_devices, l.expires_on, l.status as licence_status')
            ->orderBy('a.name')
            ->orderBy('st.name')
            ->get()
            ->map(fn (object $r) => [
                'id' => $r->id,
                'name' => $r->name,
                'login_code' => $r->login_code,
                'is_active' => (bool) $r->is_active,
                'account_id' => $r->account_id,
                'account' => $r->account,
                'account_status' => $r->account_status,
                'bills_30d' => (int) $r->bills_30d,
                'last_bill_at' => $r->last_bill_at,
                'counters' => (int) $r->counters,
                'max_devices' => $r->max_devices === null ? null : (int) $r->max_devices,
                'expires_on' => $r->expires_on,
                'licence_status' => $r->licence_status,
            ]);

        return Inertia::render('admin/Overview', [
            'totals' => [
                'accounts' => Account::query()->count(),
                'suspendedAccounts' => Account::query()->where('status', 'suspended')->count(),
                'stores' => Store::query()->count(),
                'activeLicences' => Licence::query()->where('status', 'active')->where('expires_on', '>=', $today)->count(),
                'counters' => DB::table('devices')->where('status', 'approved')->count(),
                'bills30d' => DB::table('sales')->where('status', 'completed')->where('sale_date', '>=', now()->subDays(29)->toDateString())->count(),
            ],
            'attention' => $licences,
            'usage' => $usage,
            'recent' => self::auditRows(PlatformAuditLog::query()->latest('created_at')->limit(10)),
        ]);
    }

    /**
     * @param  Builder<PlatformAuditLog>  $query
     * @return list<array<string, mixed>>
     */
    public static function auditRows($query): array
    {
        return array_values($query->with('admin:id,name')->get()->map(fn (PlatformAuditLog $log) => [
            'id' => $log->id,
            'at' => $log->created_at->toIso8601String(),
            'action' => $log->action,
            'summary' => $log->summary,
            'by' => $log->admin?->name,
            'account_id' => $log->account_id,
            'store_id' => $log->store_id,
        ])->all());
    }
}
