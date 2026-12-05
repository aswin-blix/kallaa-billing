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
 * A quotation, sales order or delivery challan of one store (Phase 12C). Not a bill: it is not in
 * sales, GST returns or customer dues. A delivery challan takes stock out when it is saved.
 * "Make bill" turns any of them into an invoice; a quotation can also become an order or a challan,
 * and an order a challan.
 *
 * @property string $id
 * @property string $account_id
 * @property string $store_id
 * @property string $kind quotation | order | challan
 * @property string $number
 * @property string $status open | done | cancelled
 * @property Carbon $doc_date
 * @property Carbon|null $valid_until
 * @property string|null $customer_id
 * @property string|null $customer_name
 * @property string|null $customer_phone
 * @property string|null $customer_gstin
 * @property string|null $customer_drug_licence_no
 * @property string|null $price_list_name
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
 * @property string|null $notes
 * @property string|null $source_document_id
 * @property string|null $next_document_id
 * @property string|null $sale_id
 * @property int|null $created_by
 * @property int|null $cancelled_by
 * @property Carbon|null $cancelled_at
 * @property string|null $cancel_reason
 * @property Carbon $created_at
 */
#[Fillable([
    'id', 'account_id', 'store_id', 'kind', 'number', 'status', 'doc_date', 'valid_until', 'customer_id', 'customer_name',
    'customer_phone', 'customer_gstin', 'customer_drug_licence_no', 'price_list_name', 'is_tax_invoice', 'is_interstate', 'item_count', 'total_qty',
    'gross_amount', 'line_discount', 'bill_discount', 'taxable_amount', 'cgst_amount', 'sgst_amount', 'igst_amount',
    'round_off', 'grand_total', 'notes', 'source_document_id', 'next_document_id', 'sale_id', 'created_by',
    'cancelled_by', 'cancelled_at', 'cancel_reason',
])]
class SaleDocument extends Model
{
    use BelongsToStore, HasUuids;

    public const QUOTATION = 'quotation';

    public const ORDER = 'order';

    public const CHALLAN = 'challan';

    public const KINDS = [self::QUOTATION, self::ORDER, self::CHALLAN];

    public const OPEN = 'open';

    public const DONE = 'done';

    public const CANCELLED = 'cancelled';

    /** Number series: document type and the mark letter before the number (SK10/2627/Q0001). */
    public const NUMBERING = [
        self::QUOTATION => ['doc_type' => 'quotation', 'mark' => 'Q'],
        self::ORDER => ['doc_type' => 'sales_order', 'mark' => 'O'],
        self::CHALLAN => ['doc_type' => 'challan', 'mark' => 'D'],
    ];

    /** What each kind can be turned into ("invoice" = a bill). */
    public const NEXT = [
        self::QUOTATION => [self::ORDER, self::CHALLAN, 'invoice'],
        self::ORDER => [self::CHALLAN, 'invoice'],
        self::CHALLAN => ['invoice'],
    ];

    /** English names, translated where shown. */
    public const LABELS = [
        self::QUOTATION => 'Quotation',
        self::ORDER => 'Sales order',
        self::CHALLAN => 'Delivery challan',
    ];

    protected function casts(): array
    {
        return [
            'doc_date' => 'date',
            'valid_until' => 'date',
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

    public function isOpen(): bool
    {
        return $this->status === self::OPEN;
    }

    public function isChallan(): bool
    {
        return $this->kind === self::CHALLAN;
    }

    /** Quotations and orders can be changed while open; a challan has already moved stock. */
    public function isEditable(): bool
    {
        return $this->isOpen() && $this->kind !== self::CHALLAN;
    }

    /** @return BelongsTo<Customer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return HasMany<SaleDocumentItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(SaleDocumentItem::class)->orderBy('line_no');
    }

    /** @return BelongsTo<SaleDocument, $this> */
    public function source(): BelongsTo
    {
        return $this->belongsTo(SaleDocument::class, 'source_document_id');
    }

    /** @return BelongsTo<SaleDocument, $this> */
    public function nextDocument(): BelongsTo
    {
        return $this->belongsTo(SaleDocument::class, 'next_document_id');
    }

    /** @return BelongsTo<Sale, $this> */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
