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
 * Money spent from a store: rent, tea, transport. Cancelled expenses stay on record.
 *
 * @property string $id
 * @property string $account_id
 * @property string $store_id
 * @property string $number
 * @property string $expense_category_id
 * @property string|null $payment_method_id
 * @property numeric-string $amount
 * @property Carbon $spent_on
 * @property string|null $paid_to
 * @property string|null $reference
 * @property string|null $notes
 * @property int|null $created_by
 * @property int|null $cancelled_by
 * @property Carbon|null $cancelled_at
 * @property Carbon $created_at
 */
#[Fillable(['account_id', 'store_id', 'number', 'expense_category_id', 'payment_method_id', 'amount', 'spent_on', 'paid_to', 'reference', 'notes', 'created_by', 'cancelled_by', 'cancelled_at'])]
class Expense extends Model
{
    use BelongsToStore, HasUuids;

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'spent_on' => 'date',
            'cancelled_at' => 'datetime',
        ];
    }

    /** URLs only open documents of the store you are working in. */
    public function resolveRouteBinding($value, $field = null): ?Model
    {
        return static::query()
            ->where('store_id', app(TenantContext::class)->currentStoreId())
            ->where($field ?? $this->getRouteKeyName(), $value)
            ->firstOrFail();
    }

    /** @return BelongsTo<ExpenseCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'expense_category_id');
    }

    /** @return BelongsTo<PaymentMethod, $this> */
    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
