<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One change to a store's stock. Append-only: the app role has no UPDATE/DELETE on this table.
 *
 * @property string $id
 * @property string $account_id
 * @property string $store_id
 * @property string $product_id
 * @property string $type
 * @property numeric-string $qty
 * @property numeric-string $unit_cost
 * @property numeric-string $value
 * @property numeric-string $qty_after
 * @property numeric-string $avg_cost_after
 * @property string|null $batch_no
 * @property Carbon|null $expiry_date
 * @property string|null $batch_id batch it moved (batch-tracked products)
 * @property string|null $source_line_id the document line it belongs to
 * @property string|null $source_type
 * @property string|null $source_id
 * @property string|null $reference
 * @property string|null $note
 * @property int|null $created_by
 * @property Carbon $moved_at
 * @property Carbon $created_at
 */
#[Fillable([
    'account_id', 'store_id', 'product_id', 'type', 'qty', 'unit_cost', 'value', 'qty_after', 'avg_cost_after',
    'batch_no', 'expiry_date', 'batch_id', 'source_line_id', 'source_type', 'source_id', 'reference', 'note', 'created_by', 'moved_at',
])]
class StockMovement extends Model
{
    use BelongsToStore, HasUuids;

    public const UPDATED_AT = null;

    public const TYPES = [
        'opening', 'purchase', 'purchase_cancel', 'purchase_return', 'sale', 'sale_cancel', 'sale_return', 'adjustment',
        'wastage', 'transfer_in', 'transfer_out', 'processing_in', 'processing_out', 'challan', 'challan_cancel',
    ];

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Stock movements cannot be changed. Record a correcting movement instead.'));
        static::deleting(fn () => throw new LogicException('Stock movements cannot be deleted.'));
    }

    protected function casts(): array
    {
        return [
            'qty' => 'decimal:3',
            'unit_cost' => 'decimal:4',
            'value' => 'decimal:2',
            'qty_after' => 'decimal:3',
            'avg_cost_after' => 'decimal:4',
            'expiry_date' => 'date',
            'moved_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
