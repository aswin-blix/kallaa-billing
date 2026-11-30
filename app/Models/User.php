<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;

/**
 * @property int $id
 * @property string|null $account_id
 * @property string $name
 * @property string $role owner | manager | cashier
 * @property bool $is_platform_admin
 * @property Carbon|null $password_reset_by_admin_at
 * @property string|null $email
 * @property string|null $username
 * @property string|null $phone
 * @property Carbon|null $email_verified_at
 * @property string|null $password
 * @property string|null $passcode
 * @property string $locale
 * @property bool $is_active
 * @property Carbon|null $last_login_at
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['account_id', 'name', 'role', 'email', 'username', 'phone', 'password', 'passcode', 'locale', 'is_active'])]
#[Hidden(['password', 'passcode', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable implements PasskeyUser
{
    use BelongsToAccount;

    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    public const ROLE_OWNER = 'owner';

    public const ROLE_MANAGER = 'manager';

    public const ROLE_CASHIER = 'cashier';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'passcode' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
            'is_platform_admin' => 'boolean',
            'is_active' => 'boolean',
            'last_login_at' => 'datetime',
            'password_reset_by_admin_at' => 'datetime',
        ];
    }

    /** Platform admins have no account. */
    public function allowsNullAccount(): bool
    {
        return (bool) $this->is_platform_admin;
    }

    /** @return BelongsToMany<Store, $this> */
    public function stores(): BelongsToMany
    {
        return $this->belongsToMany(Store::class)->withPivot('account_id');
    }

    public function isOwner(): bool
    {
        return $this->role === self::ROLE_OWNER;
    }

    public function isCashier(): bool
    {
        return $this->role === self::ROLE_CASHIER;
    }

    /** Abilities come from config/permissions.php by role. Platform admins have none inside shops. */
    /**
     * Set for this request when the user came in with a 4-character passcode on a counter: whatever their
     * role, that session can only do what a cashier can (and only in the counter's store). Manager and
     * owner work needs their full login.
     */
    private bool $counterOnly = false;

    public function limitToCounter(): void
    {
        $this->counterOnly = true;
    }

    public function isCounterSession(): bool
    {
        return $this->counterOnly;
    }

    public function hasPermission(string $ability): bool
    {
        return in_array($ability, $this->permissions(), true);
    }

    /** @return list<string> */
    public function permissions(): array
    {
        if ($this->is_platform_admin || ! $this->is_active) {
            return [];
        }

        /** @var list<string> $abilities */
        $abilities = config("permissions.{$this->role}", []);

        return $this->counterOnly
            ? array_values(array_intersect($abilities, config('permissions.'.self::ROLE_CASHIER, [])))
            : $abilities;
    }
}
