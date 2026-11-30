<?php

namespace App\Support\Auth;

use App\Http\Middleware\SetTenantContext;
use App\Models\Device;
use App\Models\Store;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Store-side logins: manager (store code + username + password) and counter
 * (4-character passcode on an approved counter). Owners use Fortify's email /
 * mobile login. Every lookup here happens before any account is known, so it
 * runs as a short system task.
 */
class StoreLogin
{
    public const MAX_ATTEMPTS = 5;

    public const LOCKOUT_SECONDS = 300;

    /** Wrong passcodes allowed across all counters of one store per lockout window. */
    public const MAX_STORE_PASSCODE_ATTEMPTS = 20;

    /** bcrypt (cost 12) of random bytes nobody knows; checked when no such login exists. */
    private const DUMMY_HASH = '$2y$12$efbdymV2UwmBPFUiMEW9Ye1S5A5lKnYtOdk9XSnwNiml4SP5lTg2m';

    public function __construct(private readonly TenantContext $context) {}

    public function staff(Request $request, string $storeCode, string $username, string $password): User
    {
        $throttleKey = 'staff-login:'.mb_strtolower($storeCode.'|'.$username).'|'.$request->ip();
        $this->ensureNotLocked($throttleKey, 'username');

        [$store, $user] = $this->context->runAsSystem(function () use ($storeCode, $username): array {
            $store = Store::query()->where('login_code', strtoupper(trim($storeCode)))->where('is_active', true)->first();
            $user = $store ? User::query()
                ->where('account_id', $store->account_id)
                ->whereRaw('lower(username) = ?', [mb_strtolower(trim($username))])
                ->where('is_active', true)
                ->first() : null;

            if ($store && $user && ! $user->isOwner() && ! $this->isAssigned($user, $store)) {
                $user = null;
            }

            return [$store, $user];
        });

        // Always run one hash check, so the reply takes as long for an unknown store or username as for a
        // wrong password and can't be used to find which ones exist.
        $hash = $user?->password ?: self::DUMMY_HASH;
        if (! Hash::check($password, $hash) || ! $store || ! $user || ! $user->password) {
            RateLimiter::hit($throttleKey, self::LOCKOUT_SECONDS);

            throw ValidationException::withMessages(['username' => __('That store code, username and password don\'t match. Check them and try again.')]);
        }

        RateLimiter::clear($throttleKey);
        $this->complete($request, $user, $store);

        return $user;
    }

    public function passcode(Request $request, Device $device, string $passcode): User
    {
        $throttleKey = 'passcode-login:'.$device->id;
        $storeKey = 'passcode-login-store:'.$device->store_id;
        $this->ensureNotLocked($throttleKey, 'passcode');
        $this->ensureNotLocked($storeKey, 'passcode', self::MAX_STORE_PASSCODE_ATTEMPTS);

        $passcode = strtoupper(trim($passcode));

        $user = $this->context->runAsSystem(function () use ($device, $passcode): ?User {
            return $this->staffWithPasscode($device->store_id)
                ->first(fn (User $candidate) => Hash::check($passcode, (string) $candidate->passcode));
        });

        if (! $user) {
            RateLimiter::hit($throttleKey, self::LOCKOUT_SECONDS);
            RateLimiter::hit($storeKey, self::LOCKOUT_SECONDS);
            $left = RateLimiter::remaining($throttleKey, self::MAX_ATTEMPTS);

            throw ValidationException::withMessages(['passcode' => $left > 0
                ? __('Wrong passcode. :count tries left before this counter locks for 5 minutes.', ['count' => $left])
                : __('Too many wrong passcodes. This counter is locked for 5 minutes.')]);
        }

        RateLimiter::clear($throttleKey);

        $this->context->runAsSystem(fn () => $device->forceFill(['last_seen_at' => now()])->save());
        $this->complete($request, $user, $device->store, $device);

        return $user;
    }

    /**
     * Staff of a store who have a passcode: assigned managers/cashiers plus the account's owners.
     *
     * @return Collection<int, User>
     */
    public function staffWithPasscode(string $storeId): Collection
    {
        $store = Store::query()->findOrFail($storeId);

        return User::query()
            ->where('account_id', $store->account_id)
            ->where('is_active', true)
            ->whereNotNull('passcode')
            ->where(fn ($query) => $query
                ->where('role', User::ROLE_OWNER)
                ->orWhereIn('id', DB::table('store_user')->where('store_id', $store->id)->select('user_id')))
            ->get();
    }

    private function isAssigned(User $user, Store $store): bool
    {
        return DB::table('store_user')->where('store_id', $store->id)->where('user_id', $user->id)->exists();
    }

    private function complete(Request $request, User $user, Store $store, ?Device $device = null): void
    {
        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $request->session()->put(SetTenantContext::SESSION_STORE, $store->id);

        if ($device) {
            $request->session()->put(SetTenantContext::SESSION_COUNTER, $device->id);
            $request->session()->put(SetTenantContext::SESSION_COUNTER_APPROVED_AT, $device->approved_at?->toIso8601String());
        } else {
            $request->session()->forget([SetTenantContext::SESSION_COUNTER, SetTenantContext::SESSION_COUNTER_APPROVED_AT]);
        }
    }

    private function ensureNotLocked(string $key, string $field, int $max = self::MAX_ATTEMPTS): void
    {
        if (RateLimiter::tooManyAttempts($key, $max)) {
            throw ValidationException::withMessages([$field => __('Too many tries. Wait :minutes minutes and try again.', [
                'minutes' => max(1, (int) ceil(RateLimiter::availableIn($key) / 60)),
            ])]);
        }
    }
}
