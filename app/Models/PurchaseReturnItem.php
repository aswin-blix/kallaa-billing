<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line sent back to the supplier, valued as its share of the purchase line.
 *
 * @property string $id
 * @property string $account_id
 * @property string $store_id
 * @property string $purchase_return_id
 * @property string $purchase_item_id
 * @property string $product_id
 * @property int $line_no
 * @property numeric-string $qty
 * @property numeric-string $gst_rate
 * @property numeric-string $taxable_amount
 * @property numeric-string $tax_amount
 * @property numeric-string $line_total
 * @property numeric-string $unit_cost
 * @property string|null $batch_no
 */
#[Fillable([
    'account_id', 'store_id', 'purchase_return_id', 'purchase_item_id', 'product_id', 'line_no', 'qty', 'gst_rate',
    'taxable_amount', 'tax_amount', 'line_total', 'unit_cost', 'batch_no',
])]
class PurchaseReturnItem extends Model
{
    use BelongsToStore, HasUuids;

    protected function casts(): array
    {
        return [
            'line_no' => 'integer',
            'qty' => 'decimal:3',
            'gst_rate' => 'decimal:2',
            'taxable_amount' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'line_total' => 'decimal:2',
            'unit_cost' => 'decimal:4',
        ];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
