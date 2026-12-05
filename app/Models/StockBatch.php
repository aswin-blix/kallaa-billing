<?php

namespace App\Models;

use App\Casts\PriceCast;
use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Stock of one batch of a product in one store (Phase 12E). Only App\Support\Stock\StockLedger
 * changes the quantity, in the same transaction as the movement; the database checks that a
 * product's batches add up to its stock.
 *
 * batch_no NULL is the "no batch" row: stock from before batches were recorded, or that came in
 * without one. It is the only row that may go below zero.
 *
 * @property string $id
 * @property string $account_id
 * @property string $store_id
 * @property string $product_id
 * @property string|null $batch_no
 * @property Carbon|null $expiry_date
 * @property numeric-string|null $mrp
 * @property numeric-string $qty
 * @property Carbon $created_at
 */
#[Fillable(['account_id', 'store_id', 'product_id', 'batch_no', 'expiry_date', 'mrp', 'qty'])]
class StockBatch extends Model
{
    use BelongsToStore, HasUuids;

    protected function casts(): array
    {
        return ['expiry_date' => 'date', 'mrp' => PriceCast::class, 'qty' => 'decimal:3'];
    }

    public function isExpiredOn(Carbon|string $date): bool
    {
        return $this->expiry_date !== null && $this->expiry_date->toDateString() < Carbon::parse($date)->toDateString();
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
