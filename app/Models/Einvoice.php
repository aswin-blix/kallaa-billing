<?php

namespace App\Models;

use App\Models\Concerns\BelongsToStore;
use App\Support\BusinessTime;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A bill or credit note to register with the Invoice Registration Portal, and the IRP's answer.
 *
 * @property string $id
 * @property string $account_id
 * @property string $store_id
 * @property string $sale_id
 * @property string $doc_type INV | CRN
 * @property string $doc_number
 * @property Carbon $doc_date
 * @property string $status pending | generated | failed | cancelled
 * @property string $provider
 * @property string|null $irn
 * @property string|null $ack_no
 * @property Carbon|null $ack_at
 * @property string|null $signed_qr
 * @property string|null $error
 * @property int $attempts
 * @property Carbon|null $cancelled_at
 * @property string|null $sale_return_id the return whose credit note this is (Phase 12D)
 */
#[Fillable([
    'account_id', 'store_id', 'sale_id', 'doc_type', 'doc_number', 'doc_date', 'status', 'provider', 'irn', 'ack_no',
    'ack_at', 'signed_qr', 'error', 'attempts', 'cancelled_at', 'sale_return_id',
])]
class Einvoice extends Model
{
    use BelongsToStore, HasUuids;

    public const INVOICE = 'INV';

    public const CREDIT_NOTE = 'CRN';

    public const PENDING = 'pending';

    public const GENERATED = 'generated';

    public const FAILED = 'failed';

    public const CANCELLED = 'cancelled';

    protected function casts(): array
    {
        return ['doc_date' => 'date', 'ack_at' => 'datetime', 'cancelled_at' => 'datetime', 'attempts' => 'integer'];
    }

    /** @return BelongsTo<Sale, $this> */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }

    /** @return BelongsTo<SaleReturn, $this> */
    public function saleReturn(): BelongsTo
    {
        return $this->belongsTo(SaleReturn::class);
    }

    /**
     * An IRN can be cancelled on the portal until the end of the day after it was made (Indian time).
     * After that the invoice stands and only a credit note can undo it.
     */
    public function canCancelOnPortal(): bool
    {
        if ($this->status !== self::GENERATED || $this->ack_at === null) {
            return false;
        }
        $deadline = CarbonImmutable::instance(BusinessTime::local($this->ack_at))->addDay()->endOfDay();

        return CarbonImmutable::instance(BusinessTime::local(now()))->lessThanOrEqualTo($deadline);
    }
}
