<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * "Receive": a customer pays off credit bills of this store. Split over the bills as sale_payments.
 *
 * @property string $id
 * @property string $account_id
 * @property string $store_id
 * @property string $number
 * @property string $customer_id
 * @property string|null $payment_method_id
 * @property numeric-string $amount
 * @property Carbon $received_on
 * @property string|null $reference
 * @property string|null $notes
 * @property int|null $created_by
 * @property numeric-string $opening_paid
 * @property Carbon|null $cancelled_at
 * @property int|null $cancelled_by
 * @property string|null $cancel_reason
 * @property Carbon $created_at
 */
#[Fillable(['account_id', 'store_id', 'number', 'customer_id', 'payment_method_id', 'amount', 'received_on', 'reference', 'notes', 'created_by'])]
class Receipt extends Model
{
    use BelongsToStore, HasUuids;

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'opening_paid' => 'decimal:2', 'received_on' => 'date', 'cancelled_at' => 'datetime'];
    }

    /** URLs only open receipts of the store you are working in. */
    public function resolveRouteBinding($value, $field = null): ?Model
    {
        return static::query()
            ->where('store_id', app(TenantContext::class)->currentStoreId())
            ->where($field ?? $this->getRouteKeyName(), $value)
            ->firstOrFail();
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsTo<PaymentMethod, $this> */
    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    /** @return HasMany<SalePayment, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(SalePayment::class);
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
