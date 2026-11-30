<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * End-of-day cash check for one store: expected vs counted cash, and the float left for tomorrow.
 *
 * @property string $id
 * @property string $account_id
 * @property string $store_id
 * @property Carbon $closing_date
 * @property numeric-string $opening_cash
 * @property numeric-string $cash_sales
 * @property numeric-string $cash_received
 * @property numeric-string $cash_refunds
 * @property numeric-string $cash_expenses
 * @property numeric-string $cash_supplier_payments
 * @property numeric-string $expected_cash
 * @property numeric-string $counted_cash
 * @property numeric-string $difference
 * @property numeric-string $handed_over
 * @property numeric-string $closing_float
 * @property array<string, mixed>|null $summary
 * @property string|null $notes
 * @property int|null $closed_by
 * @property Carbon $created_at
 */
#[Fillable(['account_id', 'store_id', 'closing_date', 'opening_cash', 'cash_sales', 'cash_received', 'cash_refunds', 'cash_expenses', 'cash_supplier_payments', 'expected_cash', 'counted_cash', 'difference', 'handed_over', 'closing_float', 'summary', 'notes', 'closed_by'])]
class DayClosing extends Model
{
    use BelongsToStore, HasUuids;

    protected function casts(): array
    {
        return [
            'closing_date' => 'date',
            'opening_cash' => 'decimal:2',
            'cash_sales' => 'decimal:2',
            'cash_received' => 'decimal:2',
            'cash_refunds' => 'decimal:2',
            'cash_expenses' => 'decimal:2',
            'cash_supplier_payments' => 'decimal:2',
            'expected_cash' => 'decimal:2',
            'counted_cash' => 'decimal:2',
            'difference' => 'decimal:2',
            'handed_over' => 'decimal:2',
            'closing_float' => 'decimal:2',
            'summary' => 'array',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    /** URLs only open day closings of the store you are working in. */
    public function resolveRouteBinding($value, $field = null): ?Model
    {
        return static::query()
            ->where('store_id', app(TenantContext::class)->currentStoreId())
            ->where($field ?? $this->getRouteKeyName(), $value)
            ->firstOrFail();
    }
}
