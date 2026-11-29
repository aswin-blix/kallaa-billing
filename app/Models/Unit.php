<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $account_id
 * @property int|null $system_unit_id
 * @property string $name
 * @property string|null $name_ta
 * @property string $short_name
 * @property string $code
 * @property int $decimals
 * @property bool $is_active
 */
#[Fillable(['account_id', 'system_unit_id', 'name', 'name_ta', 'short_name', 'code', 'decimals', 'is_active'])]
class Unit extends Model
{
    use BelongsToAccount, HasUuids;

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'decimals' => 'integer'];
    }
}
