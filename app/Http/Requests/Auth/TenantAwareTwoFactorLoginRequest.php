<?php

namespace App\Http\Requests\Auth;

use App\Support\Tenancy\TenantContext;
use Laravel\Fortify\Http\Requests\TwoFactorLoginRequest;

/**
 * Fortify loads the half-logged-in user with Model::find(), before any account
 * is known. Row-level security hides users then, so the lookup runs as a
 * system task. Bound in AppServiceProvider.
 */
class TenantAwareTwoFactorLoginRequest extends TwoFactorLoginRequest
{
    public function hasChallengedUser()
    {
        return app(TenantContext::class)->runAsSystem(fn () => parent::hasChallengedUser());
    }

    public function challengedUser()
    {
        return app(TenantContext::class)->runAsSystem(fn () => parent::challengedUser());
    }
}
