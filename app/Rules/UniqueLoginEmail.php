<?php

namespace App\Rules;

use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Email is a login, so it must be unique across every account, not only
 * inside the current one (which is all row-level security lets a user see).
 */
class UniqueLoginEmail implements ValidationRule
{
    public function __construct(private readonly ?int $ignoreUserId = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $taken = app(TenantContext::class)->runAsSystem(fn () => User::query()
            ->whereRaw('lower(email) = ?', [mb_strtolower((string) $value)])
            ->when($this->ignoreUserId, fn ($query) => $query->whereKeyNot($this->ignoreUserId))
            ->exists());

        if ($taken) {
            $fail(__('This email address is already used by another login.'));
        }
    }
}
