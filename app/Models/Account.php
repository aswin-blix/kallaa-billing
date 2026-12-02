<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Database\Factories\AccountFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The paying business. One store for an independent shop, several for a chain.
 *
 * @property string $id
 * @property string $name
 * @property string|null $contact_name
 * @property string|null $contact_email
 * @property string|null $contact_phone
 * @property string $status
 * @property string|null $business_type see App\Support\Business\BusinessType (null = not answered yet)
 */
#[Fillable(['name', 'contact_name', 'contact_email', 'contact_phone', 'status', 'business_type'])]
class Account extends Model
{
    use BelongsToAccount, HasUuids;

    /** @use HasFactory<AccountFactory> */
    use HasFactory;

    /** The account row is its own tenant key. */
    protected static function accountColumn(): string
    {
        return 'id';
    }

    /** Accounts are created by the platform, never inside another account. */
    public function allowsNullAccount(): bool
    {
        return true;
    }

    /** @return HasMany<Store, $this> */
    public function stores(): HasMany
    {
        return $this->hasMany(Store::class);
    }

    /** @return HasMany<User, $this> */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }
}
