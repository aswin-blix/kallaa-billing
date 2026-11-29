<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Money paid to a supplier against a purchase.
 *
 * @property string $id
 * @property string $account_id
 * @property string $store_id
 * @property string $purchase_id
 * @property string $supplier_id
 * @property string|null $payment_method_id
 * @property numeric-string $amount
 * @property Carbon $paid_on
 * @property string|null $reference
 * @property int|null $created_by
 */
#[Fillable(['account_id', 'store_id', 'purchase_id', 'supplier_id', 'payment_method_id', 'amount', 'paid_on', 'reference', 'created_by'])]
class PurchasePayment extends Model
{
    use BelongsToStore, HasUuids;

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'paid_on' => 'date'];
    }

    /** @return BelongsTo<PaymentMethod, $this> */
    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class);
    }
}
