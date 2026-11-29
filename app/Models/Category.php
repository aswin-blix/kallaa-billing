<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use App\Models\Concerns\HasAccountCode;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $account_id
 * @property string|null $parent_id
 * @property string $code
 * @property string $name
 * @property string|null $name_ta
 * @property string|null $description
 * @property int $sort
 * @property bool $is_active
 */
#[Fillable(['account_id', 'parent_id', 'code', 'name', 'name_ta', 'description', 'sort', 'is_active'])]
class Category extends Model
{
    use BelongsToAccount, HasAccountCode, HasUuids;

    protected static string $codeKind = 'category';

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'sort' => 'integer'];
    }

    /** @return BelongsTo<Category, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'parent_id');
    }
}
