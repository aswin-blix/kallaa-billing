<?php

namespace Database\Factories;

use App\Models\Account;
use Database\Factories\Concerns\CreatesAsSystem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Account>
 */
class AccountFactory extends Factory
{
    use CreatesAsSystem;

    public function definition(): array
    {
        return [
            'name' => fake()->company(),
            'contact_name' => fake()->name(),
            'contact_phone' => '9'.fake()->numerify('#########'),
            'status' => 'active',
        ];
    }
}
