<?php

namespace App\Support\Tenancy;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Looks users up before any account is known (login, "remember me", loading
 * the session user). Each lookup runs as a short system task, because the
 * users table is protected by row-level security.
 */
class TenantAwareUserProvider extends EloquentUserProvider
{
    public function retrieveById($identifier): ?Authenticatable
    {
        return $this->context()->runAsSystem(fn () => parent::retrieveById($identifier));
    }

    public function retrieveByToken($identifier, #[\SensitiveParameter] $token): ?Authenticatable
    {
        return $this->context()->runAsSystem(fn () => parent::retrieveByToken($identifier, $token));
    }

    public function updateRememberToken(Authenticatable $user, #[\SensitiveParameter] $token): void
    {
        $this->context()->runAsSystem(fn () => parent::updateRememberToken($user, $token));
    }

    /** @param  array<string, mixed>  $credentials */
    public function retrieveByCredentials(#[\SensitiveParameter] array $credentials): ?Authenticatable
    {
        return $this->context()->runAsSystem(fn () => parent::retrieveByCredentials($credentials));
    }

    /** @param  array<string, mixed>  $credentials */
    public function rehashPasswordIfRequired(Authenticatable $user, #[\SensitiveParameter] array $credentials, bool $force = false): void
    {
        $this->context()->runAsSystem(fn () => parent::rehashPasswordIfRequired($user, $credentials, $force));
    }

    private function context(): TenantContext
    {
        return app(TenantContext::class);
    }
}
