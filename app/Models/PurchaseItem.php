<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use App\Models\Concerns\ShowsPackQty;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $account_id
 * @property string $store_id
 * @property numeric-string $unit_factor the unit the quantity was typed in, in stock units (15 for strips of 15, 1 for stock units)
 * @property numeric-string $rate_per what the rate is for, in stock units (15 for a rate per strip of 15), decision #108
 * @property string $purchase_id
 * @property string $product_id
 * @property int $line_no
 * @property numeric-string $qty
 * @property numeric-string $free_qty
 * @property numeric-string $rate
 * @property numeric-string $discount_pct
 * @property numeric-string $gst_rate
 * @property numeric-string $taxable_amount
 * @property numeric-string $tax_amount
 * @property numeric-string $line_total
 * @property numeric-string $unit_cost
 * @property string|null $batch_no
 * @property Carbon|null $expiry_date
 * @property numeric-string|null $mrp
 * @property numeric-string|null $selling_price
 */
#[Fillable([
    'account_id', 'store_id', 'purchase_id', 'product_id', 'line_no', 'qty', 'free_qty', 'rate', 'rate_per', 'unit_factor', 'discount_pct',
    'gst_rate', 'taxable_amount', 'tax_amount', 'line_total', 'unit_cost', 'batch_no', 'expiry_date', 'mrp', 'selling_price',
])]
class PurchaseItem extends Model
{
    use BelongsToStore, HasUuids, ShowsPackQty;

    protected function casts(): array
    {
        return [
            'line_no' => 'integer',
            'qty' => 'decimal:3',
            'free_qty' => 'decimal:3',
            'rate' => 'decimal:4',
            'rate_per' => 'decimal:4',
            'unit_factor' => 'decimal:4',
            'discount_pct' => 'decimal:2',
            'gst_rate' => 'decimal:2',
            'taxable_amount' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'line_total' => 'decimal:2',
            'unit_cost' => 'decimal:4',
            'expiry_date' => 'date',
            'mrp' => 'decimal:2',
            'selling_price' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
