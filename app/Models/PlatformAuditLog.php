<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One platform-admin action. Append-only; readable only from the admin area (runs as system).
 *
 * @property string $id
 * @property int|null $admin_id
 * @property string|null $account_id
 * @property string|null $store_id
 * @property string $action
 * @property string $summary
 * @property array<string, mixed>|null $details
 * @property Carbon $created_at
 */
#[Fillable(['admin_id', 'account_id', 'store_id', 'action', 'summary', 'details'])]
class PlatformAuditLog extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['details' => 'array', 'created_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_id');
    }
}
