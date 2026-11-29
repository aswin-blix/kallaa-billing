<?php

namespace App\Support\Catalogue;

use App\Models\ExpenseCategory;
use App\Models\PaymentMethod;
use App\Models\SystemUnit;
use App\Models\Unit;

/**
 * Sensible starting masters for a new account, so a shop can bill on day one:
 * common units, payment methods and expense categories. Runs inside the
 * account's context (or as a system task with explicit account ids).
 */
class AccountDefaults
{
    public const UNITS = ['PCS', 'KG', 'G', 'LTR', 'ML', 'PKT'];

    public const PAYMENT_METHODS = [
        ['Cash', 'cash'],
        ['UPI', 'upi'],
        ['Card', 'card'],
        ['Bank transfer', 'bank'],
    ];

    public const EXPENSE_CATEGORIES = ['Rent', 'Electricity', 'Salaries', 'Transport', 'Tea & snacks', 'Repairs', 'Other'];

    public function apply(string $accountId): void
    {
        foreach (SystemUnit::query()->whereIn('code', self::UNITS)->orderBy('sort')->get() as $system) {
            $this->enableSystemUnit($accountId, $system);
        }

        foreach (self::PAYMENT_METHODS as $sort => [$name, $kind]) {
            PaymentMethod::query()->firstOrCreate(
                ['account_id' => $accountId, 'name' => $name],
                ['kind' => $kind, 'sort' => $sort],
            );
        }

        foreach (self::EXPENSE_CATEGORIES as $name) {
            ExpenseCategory::query()->firstOrCreate(['account_id' => $accountId, 'name' => $name]);
        }
    }

    public function enableSystemUnit(string $accountId, SystemUnit $system): Unit
    {
        return Unit::query()->firstOrCreate(
            ['account_id' => $accountId, 'system_unit_id' => $system->id],
            [
                'name' => $system->name,
                'name_ta' => $system->name_ta,
                'short_name' => $system->short_name,
                'code' => $system->code,
                'decimals' => $system->decimals,
            ],
        );
    }
}
