<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use App\Models\Concerns\ShowsPackQty;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a quotation, order or delivery challan, with the name and prices as printed.
 *
 * @property string $id
 * @property string $account_id
 * @property string $store_id
 * @property numeric-string $unit_factor the pack size the quantity was typed in (15 for strips of 15, 1 for stock units), decision #111
 * @property numeric-string $rate_per what the rate is for, in stock units (15 for a rate per strip of 15), decision #108
 * @property string $sale_document_id
 * @property string $product_id
 * @property int $line_no
 * @property string $name
 * @property string|null $name_ta
 * @property string|null $hsn
 * @property numeric-string $qty
 * @property numeric-string $rate
 * @property numeric-string|null $mrp
 * @property bool $price_includes_tax
 * @property numeric-string $discount_pct
 * @property numeric-string $discount_amount
 * @property numeric-string $bill_discount_share
 * @property numeric-string $gst_rate
 * @property numeric-string $taxable_amount
 * @property numeric-string $tax_amount
 * @property numeric-string $line_total
 * @property numeric-string $unit_cost challan: average cost when the goods left
 * @property bool $is_service
 */
#[Fillable([
    'account_id', 'store_id', 'sale_document_id', 'product_id', 'line_no', 'name', 'name_ta', 'hsn', 'qty', 'rate', 'rate_per', 'unit_factor', 'mrp',
    'price_includes_tax', 'discount_pct', 'discount_amount', 'bill_discount_share', 'gst_rate', 'taxable_amount',
    'tax_amount', 'line_total', 'unit_cost', 'is_service',
])]
class SaleDocumentItem extends Model
{
    use BelongsToStore, HasUuids, ShowsPackQty;

    protected function casts(): array
    {
        return [
            'line_no' => 'integer',
            'is_service' => 'boolean',
            'qty' => 'decimal:3',
            'rate' => 'decimal:2',
            'rate_per' => 'decimal:4',
            'unit_factor' => 'decimal:4',
            'mrp' => 'decimal:2',
            'price_includes_tax' => 'boolean',
            'discount_pct' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'bill_discount_share' => 'decimal:2',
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
