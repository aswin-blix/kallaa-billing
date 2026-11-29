<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Device;
use App\Models\Licence;
use App\Models\PlatformAuditLog;
use App\Models\Store;
use App\Support\Admin\AccountProvisioner;
use App\Support\Admin\Audit;
use App\Support\Admin\LicenceManager;
use App\Support\Admin\StoreRules;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** A store in the admin area: details, licence (renew, counters, plan, suspend) and its counters. */
class StoreController extends Controller
{
    public function __construct(
        private readonly AccountProvisioner $provisioner,
        private readonly LicenceManager $licences,
        private readonly Audit $audit,
    ) {}

    public function store(Request $request, Account $account): RedirectResponse
    {
        $data = $request->validate([
            ...StoreRules::store('store.', $account->id),
            ...StoreRules::licence(),
        ], StoreRules::messages('store.'), StoreRules::attributes('store.'));

        $store = $this->provisioner->addStore($account, $data['store'], [
            'plan' => $data['licence']['plan'],
            'months' => (int) $data['licence']['months'],
            'max_devices' => (int) $data['licence']['max_devices'],
        ]);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Store :name added. Its manager logs in with code :code.', ['name' => $store->name, 'code' => $store->login_code])]);

        return redirect()->route('admin.stores.show', $store);
    }

    public function show(Store $store): Response
    {
        $store->load(['account:id,name,status', 'licence']);

        return Inertia::render('admin/stores/Show', [
            'store' => [
                ...$store->only(['id', 'name', 'name_ta', 'login_code', 'invoice_prefix', 'gstin', 'address', 'city', 'state', 'state_code', 'pincode', 'phone', 'is_active']),
                'account' => $store->account?->only(['id', 'name', 'status']),
                'prefix_locked' => StoreRules::prefixLocked($store),
            ],
            'licence' => $store->licence ? [
                'id' => $store->licence->id,
                'plan' => $store->licence->plan,
                'starts_on' => $store->licence->starts_on->toDateString(),
                'expires_on' => $store->licence->expires_on->toDateString(),
                'days_left' => $store->licence->daysLeft(),
                'max_devices' => $store->licence->max_devices,
                'status' => $store->licence->status,
            ] : null,
            'devices' => Device::query()->where('store_id', $store->id)->whereIn('status', ['approved', 'pending'])
                ->orderByRaw("CASE status WHEN 'approved' THEN 0 ELSE 1 END")->orderBy('counter_code')
                ->get()->map(fn (Device $d) => [
                    'id' => $d->id,
                    'name' => $d->name,
                    'status' => $d->status,
                    'counter_code' => $d->counter_code,
                    'last_seen_at' => $d->last_seen_at?->toIso8601String(),
                ]),
            'usage' => [
                'bills_30d' => DB::table('sales')->where('store_id', $store->id)->where('status', 'completed')->where('sale_date', '>=', now()->subDays(29)->toDateString())->count(),
                'last_bill_at' => DB::table('sales')->where('store_id', $store->id)->max('sold_at'),
                'staff' => DB::table('store_user')->where('store_id', $store->id)->count(),
            ],
            'audit' => OverviewController::auditRows(PlatformAuditLog::query()->where('store_id', $store->id)->latest('created_at')->limit(30)),
            'plans' => StoreRules::PLANS,
            'months' => StoreRules::MONTHS,
        ]);
    }

    public function update(Request $request, Store $store): RedirectResponse
    {
        $data = $request->validate([
            ...StoreRules::store('', $store->account_id, $store),
            'is_active' => ['required', 'boolean'],
        ], StoreRules::messages(''), StoreRules::attributes(''));

        $data['login_code'] = strtoupper($data['login_code']);
        $data['invoice_prefix'] = strtoupper($data['invoice_prefix']);
        if ($data['invoice_prefix'] !== $store->invoice_prefix && StoreRules::prefixLocked($store)) {
            throw ValidationException::withMessages(['invoice_prefix' => __('This store already has numbered bills, so its prefix can\'t change.')]);
        }

        $store->fill($data);
        $changed = array_keys($store->getDirty());
        $store->save();
        if ($changed !== []) {
            $this->audit->record('store.updated', "Store {$store->name} changed: ".implode(', ', $changed), $store->account_id, $store->id);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Saved.')]);

        return back();
    }

    public function renew(Request $request, Store $store): RedirectResponse
    {
        $data = $request->validate([
            'months' => ['required', 'integer', Rule::in(StoreRules::MONTHS)],
            'note' => ['nullable', 'string', 'max:200'],
        ]);

        $licence = $this->findLicence($store);
        $this->licences->renew($licence, (int) $data['months'], $data['note'] ?? null);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Licence renewed until :date.', ['date' => $licence->fresh()?->expires_on->format('d-m-Y')])]);

        return back();
    }

    private function findLicence(Store $store): Licence
    {
        return Licence::query()->where('store_id', $store->id)->firstOrFail();
    }

    public function updateLicence(Request $request, Store $store): RedirectResponse
    {
        $data = $request->validate([
            'plan' => ['required', Rule::in(StoreRules::PLANS)],
            'max_devices' => ['required', 'integer', 'min:1', 'max:50'],
            // Sent only when the admin changed the date, so a stale page can't undo a renewal.
            'expires_on' => ['nullable', 'date_format:Y-m-d'],
            'status' => ['required', Rule::in(['active', 'suspended'])],
            'note' => ['nullable', 'string', 'max:200'],
        ]);

        $licence = $this->findLicence($store);
        DB::transaction(function () use ($licence, $data): void {
            $this->licences->setPlan($licence, $data['plan']);
            $this->licences->setDevices($licence, (int) $data['max_devices']);
            if (! empty($data['expires_on']) && $data['expires_on'] !== $licence->expires_on->toDateString()) {
                $this->licences->setExpiry($licence, $data['expires_on'], $data['note'] ?? null);
            }
            $this->licences->setStatus($licence, $data['status'] === 'active', $data['note'] ?? null);
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Licence saved.')]);

        return back();
    }

    public function revokeDevice(Store $store, string $device): RedirectResponse
    {
        /** @var Device $model */
        $model = Device::query()->where('store_id', $store->id)->findOrFail($device);
        if ($model->status !== 'revoked') {
            $model->update(['status' => 'revoked']);
            $this->audit->record('device.revoked', "Counter {$model->name}".($model->counter_code ? " ({$model->counter_code})" : '').' revoked', $store->account_id, $store->id);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Counter removed. It can no longer bill.')]);

        return back();
    }
}
