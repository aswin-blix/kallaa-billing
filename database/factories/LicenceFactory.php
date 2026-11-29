<?php

namespace Database\Factories;

use App\Models\Licence;
use App\Models\Store;
use Database\Factories\Concerns\CreatesAsSystem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Licence>
 */
class LicenceFactory extends Factory
{
    use CreatesAsSystem;

    public function definition(): array
    {
        return [
            'store_id' => Store::factory(),
            'account_id' => fn (array $attributes) => Store::query()->withoutGlobalScopes()->whereKey($attributes['store_id'])->value('account_id'),
            'plan' => 'standard',
            'starts_on' => now()->toDateString(),
            'expires_on' => now()->addDays(30)->toDateString(),
            'max_devices' => 2,
            'status' => 'active',
        ];
    }
}
