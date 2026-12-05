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
use Illuminate\Support\Facades\URL;

/**
 * A customer bill made at a counter, or an invoice made in the back office (mode 'office'). Final when saved; cancelling reverses stock and credit.
 * The id is made by the browser so a repeated submit returns the same bill.
 *
 * @property string $id
 * @property string $account_id
 * @property string $store_id
 * @property string $number
 * @property string $status
 * @property Carbon $sale_date
 * @property Carbon $sold_at
 * @property string $counter_code
 * @property string|null $device_id
 * @property string $mode
 * @property string|null $customer_id
 * @property string|null $customer_name
 * @property string|null $customer_phone
 * @property string|null $customer_gstin
 * @property string|null $customer_drug_licence_no
 * @property bool $is_tax_invoice
 * @property bool $is_interstate
 * @property int $item_count
 * @property numeric-string $total_qty
 * @property numeric-string $gross_amount
 * @property numeric-string $line_discount
 * @property numeric-string $bill_discount
 * @property numeric-string $taxable_amount
 * @property numeric-string $cgst_amount
 * @property numeric-string $sgst_amount
 * @property numeric-string $igst_amount
 * @property numeric-string $round_off
 * @property numeric-string $grand_total
 * @property numeric-string $paid_amount
 * @property numeric-string $tendered_amount
 * @property numeric-string $change_returned
 * @property numeric-string $refunded_amount
 * @property numeric-string $cost_amount
 * @property string|null $notes
 * @property int|null $created_by
 * @property int|null $cancelled_by
 * @property Carbon|null $cancelled_at
 * @property string|null $cancel_reason
 * @property string|null $credit_note_number
 * @property Carbon|null $credit_note_date
 * @property Carbon $created_at
 * @property string $origin online | offline
 * @property Carbon|null $synced_at
 * @property int|null $synced_by
 * @property string|null $printed_number
 * @property list<array{code: string, message: string}>|null $sync_issues
 * @property Carbon|null $reviewed_at
 * @property int|null $reviewed_by
 * @property string|null $price_list_name
 * @property Carbon|null $due_date when an unpaid office invoice should be paid
 * @property string|null $source_document_id the quotation, order or challan it was made from
 * @property numeric-string $returned_amount value of the items returned (credit notes of Phase 12D)
 * @property-read numeric-string $balance_due
 */
#[Fillable([
    'id', 'account_id', 'store_id', 'number', 'status', 'sale_date', 'sold_at', 'counter_code', 'device_id', 'mode',
    'customer_id', 'customer_name', 'customer_phone', 'customer_gstin', 'customer_drug_licence_no', 'price_list_name', 'is_tax_invoice', 'is_interstate',
    'item_count', 'total_qty', 'gross_amount', 'line_discount', 'bill_discount', 'taxable_amount', 'cgst_amount',
    'sgst_amount', 'igst_amount', 'round_off', 'grand_total', 'paid_amount', 'tendered_amount', 'change_returned',
    'refunded_amount', 'cost_amount', 'notes', 'created_by', 'cancelled_by', 'cancelled_at', 'cancel_reason',
    'credit_note_number', 'credit_note_date',
    'origin', 'synced_at', 'synced_by', 'printed_number', 'sync_issues', 'reviewed_at', 'reviewed_by',
    'due_date', 'source_document_id', 'returned_amount',
])]
class Sale extends Model
{
    use BelongsToStore, HasUuids;

    /** How long a bill link sent to the customer keeps working. */
    public const SHARE_LINK_DAYS = 90;

    public const COMPLETED = 'completed';

    public const CANCELLED = 'cancelled';

    public const MODES = ['simple', 'quick', 'expert'];

    /** An invoice made in the back office (no counter): mode 'office', counter code '0'. */
    public const OFFICE = 'office';

    /** The series letter of office invoices. Counters use A–Z and 1–9, never 0. */
    public const OFFICE_SERIES = '0';

    public const ONLINE = 'online';

    public const OFFLINE = 'offline';

    protected function casts(): array
    {
        return [
            'sale_date' => 'date',
            'sold_at' => 'datetime',
            'is_tax_invoice' => 'boolean',
            'is_interstate' => 'boolean',
            'item_count' => 'integer',
            'total_qty' => 'decimal:3',
            'gross_amount' => 'decimal:2',
            'line_discount' => 'decimal:2',
            'bill_discount' => 'decimal:2',
            'taxable_amount' => 'decimal:2',
            'cgst_amount' => 'decimal:2',
            'sgst_amount' => 'decimal:2',
            'igst_amount' => 'decimal:2',
            'round_off' => 'decimal:2',
            'grand_total' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'tendered_amount' => 'decimal:2',
            'change_returned' => 'decimal:2',
            'refunded_amount' => 'decimal:2',
            'cost_amount' => 'decimal:2',
            'cancelled_at' => 'datetime',
            'credit_note_date' => 'date',
            'synced_at' => 'datetime',
            'sync_issues' => 'array',
            'reviewed_at' => 'datetime',
            'due_date' => 'date',
            'returned_amount' => 'decimal:2',
        ];
    }

    /** URLs only open bills of the store you are working in. */
    public function resolveRouteBinding($value, $field = null): ?Model
    {
        return static::query()
            ->where('store_id', app(TenantContext::class)->currentStoreId())
            ->where($field ?? $this->getRouteKeyName(), $value)
            ->firstOrFail();
    }

    public function isOffice(): bool
    {
        return $this->mode === self::OFFICE;
    }

    public function isCompleted(): bool
    {
        return $this->status === self::COMPLETED;
    }

    /** What is still owed: the total less what was paid and what was returned. */
    /** @return numeric-string */
    public function getBalanceDueAttribute(): string
    {
        return $this->status === self::COMPLETED ? bcsub(bcsub($this->grand_total, $this->paid_amount, 2), $this->returned_amount ?? '0', 2) : '0.00';
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return BelongsTo<Store, $this> */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /** @return HasMany<SaleItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(SaleItem::class)->orderBy('line_no');
    }

    /** @return HasMany<SalePayment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(SalePayment::class)->orderBy('paid_on')->orderBy('created_at');
    }

    /** @return HasMany<SaleReturn, $this> */
    public function returns(): HasMany
    {
        return $this->hasMany(SaleReturn::class)->orderBy('created_at');
    }

    /** @return BelongsTo<SaleDocument, $this> */
    public function sourceDocument(): BelongsTo
    {
        return $this->belongsTo(SaleDocument::class, 'source_document_id');
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Signed link to this bill for the customer (WhatsApp / SMS); expires after SHARE_LINK_DAYS. */
    public function shareUrl(): string
    {
        return URL::temporarySignedRoute('bills.public', now()->addDays(self::SHARE_LINK_DAYS), ['sale' => $this->id]);
    }
}
