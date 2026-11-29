<?php

namespace Tests\Concerns;

use App\Models\Device;
use App\Models\Licence;
use App\Models\Store;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Str;

/** Small builders for store / staff / counter fixtures. */
trait BuildsStores
{
    /** @param array<string, mixed> $attributes */
    protected function storeWithLicence(array $attributes = [], int $maxDevices = 2, int $daysLeft = 30): Store
    {
        $store = Store::factory()->create($attributes);
        Licence::factory()->create([
            'store_id' => $store->id,
            'max_devices' => $maxDevices,
            'expires_on' => now()->addDays($daysLeft)->toDateString(),
        ]);

        return $store;
    }

    /** @param array<string, mixed> $attributes */
    protected function staffMember(Store $store, string $role, array $attributes = []): User
    {
        $user = User::factory()->create([
            'account_id' => $store->account_id,
            'role' => $role,
            'email' => null,
            ...$attributes,
        ]);

        app(TenantContext::class)->runAsSystem(fn () => $user->stores()->attach($store->id, ['account_id' => $store->account_id]));

        return $user;
    }

    protected function counter(Store $store, string $status = 'approved', ?string $key = null, ?string $code = 'A'): Device
    {
        return app(TenantContext::class)->runAsSystem(fn () => Device::query()->create([
            'account_id' => $store->account_id,
            'store_id' => $store->id,
            'device_key' => $key ?? (string) Str::uuid7(),
            'name' => 'Counter '.($code ?? '?'),
            'status' => $status,
            'counter_code' => $status === 'pending' ? null : $code,
        ]));
    }
}
