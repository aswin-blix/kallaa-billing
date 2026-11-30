<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Models\Licence;
use App\Support\Counters\CounterDevices;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Billing counters of the current store. Managers and owners only. */
class CounterController extends Controller
{
    public function __construct(
        private readonly CounterDevices $counters,
        private readonly TenantContext $context,
    ) {}

    public function index(Request $request): Response
    {
        $storeId = $this->context->requireCurrentStoreId();
        $licence = Licence::query()->where('store_id', $storeId)->first();
        $thisBrowser = $this->counters->keyFor($request);

        $devices = Device::query()
            ->where('store_id', $storeId)
            ->orderByRaw("case status when 'pending' then 0 when 'approved' then 1 else 2 end")
            ->orderBy('counter_code')
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (Device $device) => [
                'id' => $device->id,
                'name' => $device->name,
                'status' => $device->status,
                'code' => $device->counter_code,
                'lastSeenAt' => $device->last_seen_at?->toIso8601String(),
                'requestedAt' => $device->created_at?->toIso8601String(),
                'userAgent' => $device->user_agent,
                'isThisBrowser' => $device->device_key === $thisBrowser,
            ]);

        return Inertia::render('counters/Index', [
            'devices' => $devices,
            'maxDevices' => $licence->max_devices ?? 0,
            'approvedCount' => $devices->where('status', 'approved')->count(),
            'thisBrowserRegistered' => $devices->contains(fn ($d) => $d['isThisBrowser'] && $d['status'] !== 'revoked'),
        ]);
    }

    /** Register the browser the manager is using right now, approved straight away. */
    public function registerThisBrowser(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:60']]);
        $storeId = $this->context->requireCurrentStoreId();
        $key = $this->counters->keyFor($request);

        $device = Device::query()->where('store_id', $storeId)->where('device_key', $key)->first()
            ?? Device::query()->create([
                'device_key' => $key,
                'name' => trim($data['name']),
                'status' => 'pending',
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
            ]);

        $device->name = trim($data['name']);
        $this->counters->approve($device, (int) $request->user()?->id);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('This browser is now counter :code.', ['code' => $device->counter_code])]);

        return back();
    }

    public function approve(Request $request, Device $device): RedirectResponse
    {
        // Only a waiting request can be approved; a removed counter stays removed (its browser can ask again).
        abort_if($device->status !== 'pending', 422);
        $this->counters->approve($device, (int) $request->user()?->id);

        Inertia::flash('toast', ['type' => 'success', 'message' => __(':name is now counter :code.', ['name' => $device->name, 'code' => $device->counter_code])]);

        return back();
    }

    public function rename(Request $request, Device $device): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:60']]);
        $device->update(['name' => trim($data['name'])]);

        return back();
    }

    /** Pending requests are deleted; approved counters are revoked so their code is never reused. */
    public function destroy(Device $device): RedirectResponse
    {
        if ($device->status === 'pending' && $device->counter_code === null) {
            $device->delete();

            Inertia::flash('toast', ['type' => 'success', 'message' => __('Request from :name declined.', ['name' => $device->name])]);

            return back();
        }

        $this->counters->revoke($device);

        Inertia::flash('toast', ['type' => 'success', 'message' => __(':name can no longer bill. Anyone logged in there has been signed out.', ['name' => $device->name])]);

        return back();
    }
}
