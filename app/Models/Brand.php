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
 * @property int $sort
 * @property bool $is_active
 */
#[Fillable(['account_id', 'code', 'name', 'sort', 'is_active'])]
class Brand extends Model
{
    use BelongsToAccount, HasAccountCode, HasUuids;

    protected static string $codeKind = 'brand';

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'sort' => 'integer'];
    }
}
