<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use App\Models\Concerns\HasAccountCode;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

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
 * @property string $opening_balance
 * @property string|null $notes
 * @property bool $is_active
 */
#[Fillable(['account_id', 'code', 'name', 'phone', 'email', 'address', 'city', 'state', 'state_code', 'pincode', 'gstin', 'drug_licence_no', 'opening_balance', 'notes', 'is_active'])]
class Supplier extends Model
{
    use BelongsToAccount, HasAccountCode, HasUuids;

    protected static string $codeKind = 'supplier';

    protected function casts(): array
    {
        return ['opening_balance' => 'decimal:2', 'is_active' => 'boolean'];
    }
}
