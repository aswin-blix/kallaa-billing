<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One returned line: its share of the bill line, in proportion to the quantity brought back.
 *
 * @property string $id
 * @property string $account_id
 * @property string $store_id
 * @property numeric-string $rate_per what the rate is for, in stock units (15 for a rate per strip of 15), decision #108
 * @property string $sale_return_id
 * @property string $sale_item_id
 * @property string $product_id
 * @property int $line_no
 * @property string $name
 * @property string|null $name_ta
 * @property string|null $hsn
 * @property bool $is_service
 * @property numeric-string $qty
 * @property numeric-string $rate
 * @property bool $price_includes_tax
 * @property numeric-string $discount_amount
 * @property numeric-string $bill_discount_share
 * @property numeric-string $gst_rate
 * @property numeric-string $taxable_amount
 * @property numeric-string $tax_amount
 * @property numeric-string $line_total
 * @property numeric-string $unit_cost
 * @property bool $restock
 */
#[Fillable([
    'account_id', 'store_id', 'sale_return_id', 'sale_item_id', 'product_id', 'line_no', 'name', 'name_ta', 'hsn',
    'is_service', 'qty', 'rate', 'rate_per', 'price_includes_tax', 'discount_amount', 'bill_discount_share', 'gst_rate',
    'taxable_amount', 'tax_amount', 'line_total', 'unit_cost', 'restock',
])]
class SaleReturnItem extends Model
{
    use BelongsToStore, HasUuids;

    protected function casts(): array
    {
        return [
            'line_no' => 'integer',
            'is_service' => 'boolean',
            'qty' => 'decimal:3',
            'rate' => 'decimal:2',
            'rate_per' => 'decimal:4',
            'price_includes_tax' => 'boolean',
            'discount_amount' => 'decimal:2',
            'bill_discount_share' => 'decimal:2',
            'gst_rate' => 'decimal:2',
            'taxable_amount' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'line_total' => 'decimal:2',
            'unit_cost' => 'decimal:4',
            'restock' => 'boolean',
        ];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
