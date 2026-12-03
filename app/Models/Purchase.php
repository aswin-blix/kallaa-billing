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
 * A supplier bill entered at a store. Draft → Posted (adds stock) → Cancelled (reverses it).
 *
 * @property string $id
 * @property string $account_id
 * @property string $store_id
 * @property string|null $number
 * @property string $status
 * @property string $supplier_id
 * @property string|null $supplier_invoice_no
 * @property Carbon|null $supplier_invoice_date
 * @property Carbon $purchase_date
 * @property bool $is_interstate
 * @property bool $prices_include_tax
 * @property numeric-string $gross_amount
 * @property numeric-string $discount_amount
 * @property numeric-string $taxable_amount
 * @property numeric-string $cgst_amount
 * @property numeric-string $sgst_amount
 * @property numeric-string $igst_amount
 * @property numeric-string $other_charges
 * @property numeric-string $round_off
 * @property numeric-string $grand_total
 * @property numeric-string $paid_amount
 * @property string|null $notes
 * @property int|null $created_by
 * @property int|null $posted_by
 * @property Carbon|null $posted_at
 * @property int|null $cancelled_by
 * @property Carbon|null $cancelled_at
 * @property bool $no_itc
 * @property numeric-string $returned_amount value of goods sent back (debit notes of Phase 12D)
 * @property-read numeric-string $balance_due
 */
#[Fillable([
    'account_id', 'store_id', 'number', 'status', 'supplier_id', 'supplier_invoice_no', 'supplier_invoice_date',
    'purchase_date', 'is_interstate', 'prices_include_tax', 'gross_amount', 'discount_amount', 'taxable_amount',
    'cgst_amount', 'sgst_amount', 'igst_amount', 'other_charges', 'round_off', 'grand_total', 'paid_amount',
    'notes', 'created_by', 'posted_by', 'posted_at', 'cancelled_by', 'cancelled_at', 'returned_amount',
])]
class Purchase extends Model
{
    use BelongsToStore, HasUuids;

    public const DRAFT = 'draft';

    public const POSTED = 'posted';

    public const CANCELLED = 'cancelled';

    protected function casts(): array
    {
        return [
            'supplier_invoice_date' => 'date',
            'purchase_date' => 'date',
            'is_interstate' => 'boolean',
            'no_itc' => 'boolean',
            'prices_include_tax' => 'boolean',
            'gross_amount' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'taxable_amount' => 'decimal:2',
            'cgst_amount' => 'decimal:2',
            'sgst_amount' => 'decimal:2',
            'igst_amount' => 'decimal:2',
            'other_charges' => 'decimal:2',
            'round_off' => 'decimal:2',
            'grand_total' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'returned_amount' => 'decimal:2',
            'posted_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /** URLs only open purchases of the store you are working in. */
    public function resolveRouteBinding($value, $field = null): ?Model
    {
        return static::query()
            ->where('store_id', app(TenantContext::class)->currentStoreId())
            ->where($field ?? $this->getRouteKeyName(), $value)
            ->firstOrFail();
    }

    public function isDraft(): bool
    {
        return $this->status === self::DRAFT;
    }

    public function isPosted(): bool
    {
        return $this->status === self::POSTED;
    }

    /** What the store still owes: the total less what was paid and what was sent back. */
    /** @return numeric-string */
    public function getBalanceDueAttribute(): string
    {
        return $this->status === self::POSTED ? bcsub(bcsub($this->grand_total, $this->paid_amount, 2), $this->returned_amount ?? '0', 2) : '0.00';
    }

    /** @return HasMany<PurchaseReturn, $this> */
    public function returns(): HasMany
    {
        return $this->hasMany(PurchaseReturn::class)->orderBy('created_at');
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** @return HasMany<PurchaseItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(PurchaseItem::class)->orderBy('line_no');
    }

    /** @return HasMany<PurchasePayment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(PurchasePayment::class)->orderBy('paid_on')->orderBy('created_at');
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
