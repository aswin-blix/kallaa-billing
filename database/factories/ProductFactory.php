<?php

namespace Database\Factories;

use App\Models\Account;
use App\Models\Product;
use App\Models\Unit;
use Database\Factories\Concerns\CreatesAsSystem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Product>
 */
class ProductFactory extends Factory
{
    use CreatesAsSystem;

    public function definition(): array
    {
        return [
            'account_id' => Account::factory(),
            'unit_id' => fn (array $attributes) => Unit::query()->withoutGlobalScopes()->firstOrCreate(
                ['account_id' => $attributes['account_id'], 'code' => 'PCS'],
                ['name' => 'Pieces', 'short_name' => 'pcs', 'decimals' => 0],
            )->id,
            'name' => strtoupper(implode(' ', (array) fake()->unique()->words(2))),
            'purchase_price' => 40,
            'selling_price' => 50,
            'gst_rate' => 5,
            'price_includes_tax' => true,
            'track_stock' => true,
            'is_active' => true,
        ];
    }
}
