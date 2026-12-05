<?php

namespace App\Models;

use App\Casts\PriceCast;
use App\Models\Concerns\BelongsToTwoStores;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One batch carried by a transfer line (Phase 12E), readable by both stores, so the receiving store
 * gets the same batch number, expiry and MRP.
 *
 * @property string $id
 * @property string $account_id
 * @property string $store_id
 * @property string $to_store_id
 * @property string $stock_transfer_item_id
 * @property string|null $batch_no
 * @property Carbon|null $expiry_date
 * @property numeric-string|null $mrp
 * @property numeric-string $qty
 */
#[Fillable(['account_id', 'store_id', 'to_store_id', 'stock_transfer_item_id', 'batch_no', 'expiry_date', 'mrp', 'qty'])]
class StockTransferBatch extends Model
{
    use BelongsToTwoStores, HasUuids;

    protected function casts(): array
    {
        return ['expiry_date' => 'date', 'mrp' => PriceCast::class, 'qty' => 'decimal:3'];
    }
}
