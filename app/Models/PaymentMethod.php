<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $account_id
 * @property string $name
 * @property string $kind cash | upi | card | bank | wallet | other
 * @property int $sort
 * @property bool $is_active
 */
#[Fillable(['account_id', 'name', 'kind', 'sort', 'is_active'])]
class PaymentMethod extends Model
{
    use BelongsToAccount, HasUuids;

    public const KINDS = ['cash', 'upi', 'card', 'bank', 'wallet', 'other'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'sort' => 'integer'];
    }
}
