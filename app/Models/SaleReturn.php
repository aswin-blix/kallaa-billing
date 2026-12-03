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
 * Items of a bill brought back: a credit note in the store's credit note series. Final once saved.
 * The money first comes off what was still owed on the bill (due_reduced); the rest is paid back.
 *
 * @property string $id
 * @property string $account_id
 * @property string $store_id
 * @property string $sale_id
 * @property string $number
 * @property Carbon $return_date
 * @property string|null $customer_id
 * @property string|null $customer_name
 * @property string|null $customer_gstin
 * @property bool $is_tax_invoice
 * @property bool $is_interstate
 * @property int $item_count
 * @property numeric-string $total_qty
 * @property numeric-string $taxable_amount
 * @property numeric-string $cgst_amount
 * @property numeric-string $sgst_amount
 * @property numeric-string $igst_amount
 * @property numeric-string $round_off
 * @property numeric-string $grand_total
 * @property numeric-string $due_reduced
 * @property numeric-string $refund_amount
 * @property string|null $refund_method_id
 * @property string|null $refund_kind
 * @property string|null $refund_reference
 * @property numeric-string $cost_amount
 * @property string|null $reason
 * @property int|null $created_by
 * @property Carbon $created_at
 */
#[Fillable([
    'account_id', 'store_id', 'sale_id', 'number', 'return_date', 'customer_id', 'customer_name', 'customer_gstin',
    'is_tax_invoice', 'is_interstate', 'item_count', 'total_qty', 'taxable_amount', 'cgst_amount', 'sgst_amount',
    'igst_amount', 'round_off', 'grand_total', 'due_reduced', 'refund_amount', 'refund_method_id', 'refund_kind',
    'refund_reference', 'cost_amount', 'reason', 'created_by',
])]
class SaleReturn extends Model
{
    use BelongsToStore, HasUuids;

    protected function casts(): array
    {
        return [
            'return_date' => 'date',
            'is_tax_invoice' => 'boolean',
            'is_interstate' => 'boolean',
            'item_count' => 'integer',
            'total_qty' => 'decimal:3',
            'taxable_amount' => 'decimal:2',
            'cgst_amount' => 'decimal:2',
            'sgst_amount' => 'decimal:2',
            'igst_amount' => 'decimal:2',
            'round_off' => 'decimal:2',
            'grand_total' => 'decimal:2',
            'due_reduced' => 'decimal:2',
            'refund_amount' => 'decimal:2',
            'cost_amount' => 'decimal:2',
        ];
    }

    /** URLs only open returns of the store you are working in. */
    public function resolveRouteBinding($value, $field = null): ?Model
    {
        return static::query()
            ->where('store_id', app(TenantContext::class)->currentStoreId())
            ->where($field ?? $this->getRouteKeyName(), $value)
            ->firstOrFail();
    }

    /** @return BelongsTo<Sale, $this> */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    /** @return HasMany<SaleReturnItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(SaleReturnItem::class)->orderBy('line_no');
    }

    /** @return BelongsTo<PaymentMethod, $this> */
    public function refundMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class, 'refund_method_id');
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
