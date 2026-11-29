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
 * @property bool $is_active
 */
#[Fillable(['account_id', 'name', 'is_active'])]
class ExpenseCategory extends Model
{
    use BelongsToAccount, HasUuids;

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
