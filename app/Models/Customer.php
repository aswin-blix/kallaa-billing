<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use App\Models\Concerns\HasAccountCode;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $account_id
 * @property string $code
 * @property string $name
 * @property string|null $phone
 * @property string|null $email
 * @property string|null $address
 * @property string|null $city
 * @property string|null $state
 * @property string|null $state_code
 * @property string|null $pincode
 * @property string|null $gstin
 * @property string|null $drug_licence_no
 * @property string $credit_limit
 * @property string $opening_balance
 * @property numeric-string $due_amount
 * @property numeric-string $opening_due
 * @property string|null $notes
 * @property bool $is_active
 * @property string|null $price_list_id
 * @property Carbon|null $updated_at
 */
#[Fillable(['account_id', 'code', 'name', 'phone', 'email', 'address', 'city', 'state', 'state_code', 'pincode', 'gstin', 'drug_licence_no', 'credit_limit', 'opening_balance', 'notes', 'is_active', 'price_list_id'])]
class Customer extends Model
{
    use BelongsToAccount, HasAccountCode, HasUuids;

    protected static string $codeKind = 'customer';

    protected function casts(): array
    {
        return ['credit_limit' => 'decimal:2', 'opening_balance' => 'decimal:2', 'due_amount' => 'decimal:2', 'is_active' => 'boolean'];
    }

    /** @return BelongsTo<PriceList, $this> */
    public function priceList(): BelongsTo
    {
        return $this->belongsTo(PriceList::class);
    }
}
