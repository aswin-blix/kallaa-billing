<?php

namespace App\Support\Counters;

use App\Http\Middleware\EnsureDeviceKey;
use App\Models\Device;
use App\Models\Licence;
use App\Models\Store;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Billing counters: one browser per row, registered to one store.
 * Lookups by device key happen before login, so they run as system tasks.
 */
class CounterDevices
{
    /** Letters first, then digits. "0" is reserved for back-office documents. */
    public const CODES = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ123456789';

    public const MAX_PENDING_PER_STORE = 10;

    public function __construct(private readonly TenantContext $context) {}

    public function keyFor(Request $request): string
    {
        return (string) $request->attributes->get(EnsureDeviceKey::ATTRIBUTE);
    }

    /** The counter record for this browser, newest first; ignores revoked ones. */
    public function forRequest(Request $request): ?Device
    {
        $key = $this->keyFor($request);

        return $this->context->runAsSystem(fn () => Device::query()
            ->where('device_key', $key)
            ->whereIn('status', ['approved', 'pending'])
            ->orderByRaw("case when status = 'approved' then 0 else 1 end")
            ->latest('updated_at')
            ->with('store')
            ->first());
    }

    /** A browser asks to become a counter of the store with this login code. */
    public function request(Request $request, string $storeCode, string $name): Device
    {
        $key = $this->keyFor($request);

        return $this->context->runAsSystem(function () use ($request, $key, $storeCode, $name): Device {
            $store = Store::query()->where('login_code', strtoupper(trim($storeCode)))->where('is_active', true)->first();

            if (! $store) {
                throw ValidationException::withMessages(['store_code' => __('No active store uses that code. Check it with your manager.')]);
            }

            $existing = Device::query()->where('store_id', $store->id)->where('device_key', $key)->first();

            if ($existing) {
                if ($existing->status === 'revoked') {
                    $existing->update(['status' => 'pending', 'name' => $name, 'approved_by' => null, 'approved_at' => null]);
                }

                return $existing->refresh();
            }

            $pending = Device::query()->where('store_id', $store->id)->where('status', 'pending')->count();

            if ($pending >= self::MAX_PENDING_PER_STORE) {
                throw ValidationException::withMessages(['store_code' => __('This store already has too many counter requests waiting. Ask your manager to review them.')]);
            }

            return Device::query()->create([
                'account_id' => $store->account_id,
                'store_id' => $store->id,
                'device_key' => $key,
                'name' => $name,
                'status' => 'pending',
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
            ]);
        });
    }

    /**
     * Approve a counter in the current store and give it the next free code.
     * Runs inside the manager's context, so another store's device is invisible.
     */
    public function approve(Device $device, int $approvedBy): Device
    {
        return DB::transaction(function () use ($device, $approvedBy): Device {
            $licence = Licence::query()->where('store_id', $device->store_id)->lockForUpdate()->first();
            $approved = Device::query()->where('store_id', $device->store_id)->where('status', 'approved')->count();

            if (! $licence || ! $licence->isUsable()) {
                throw ValidationException::withMessages(['device' => __('This store\'s licence is not active, so new counters cannot be approved.')]);
            }

            if ($approved >= $licence->max_devices) {
                throw ValidationException::withMessages(['device' => __('All :count counters on this licence are in use. Remove one first, or ask for a bigger licence.', ['count' => $licence->max_devices])]);
            }

            $device->forceFill([
                'status' => 'approved',
                'counter_code' => $device->counter_code ?? $this->nextCode($device->store_id),
                'approved_by' => $approvedBy,
                'approved_at' => now(),
            ])->save();

            return $device;
        });
    }

    public function revoke(Device $device): void
    {
        $device->update(['status' => 'revoked']);
    }

    /** Codes are never reused, so a revoked counter's offline bills can't clash with a new one. */
    private function nextCode(string $storeId): string
    {
        $used = Device::query()->where('store_id', $storeId)->whereNotNull('counter_code')->pluck('counter_code')->all();

        foreach (str_split(self::CODES) as $code) {
            if (! in_array($code, $used, true)) {
                return $code;
            }
        }

        throw ValidationException::withMessages(['device' => __('This store has used every counter code. Contact support.')]);
    }
}
