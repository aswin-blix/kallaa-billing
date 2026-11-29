<?php

namespace Database\Factories;

use App\Models\Account;
use App\Models\Store;
use Database\Factories\Concerns\CreatesAsSystem;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Store>
 */
class StoreFactory extends Factory
{
    use CreatesAsSystem;

    public function definition(): array
    {
        return [
            'account_id' => Account::factory(),
            'login_code' => strtoupper(Str::random(6)),
            'name' => fake()->company().' Stores',
            'city' => 'Chennai',
            'state' => 'Tamil Nadu',
            'state_code' => '33',
            'invoice_prefix' => strtoupper(fake()->unique()->lexify('???')),
            'is_active' => true,
        ];
    }
}
