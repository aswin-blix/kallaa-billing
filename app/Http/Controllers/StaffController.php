<?php

namespace App\Http\Controllers;

use App\Models\Store;
use App\Models\User;
use App\Rules\UniqueLoginEmail;
use App\Support\Auth\StoreLogin;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Staff of the current store. Owners add managers and cashiers; managers add
 * cashiers. Owners themselves are listed but managed from their own settings.
 */
class StaffController extends Controller
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly StoreLogin $logins,
    ) {}

    public function index(Request $request): Response
    {
        $store = Store::query()->findOrFail($this->context->requireCurrentStoreId());

        $staff = User::query()
            ->where(fn ($query) => $query
                ->where('role', User::ROLE_OWNER)
                ->orWhereIn('id', DB::table('store_user')->where('store_id', $store->id)->select('user_id')))
            ->orderByRaw("case role when 'owner' then 0 when 'manager' then 1 else 2 end")
            ->orderBy('name')
            ->get()
            ->map(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->name,
                'role' => $user->role,
                'username' => $user->username,
                'email' => $user->email,
                'phone' => $user->phone,
                'hasPasscode' => $user->passcode !== null,
                'hasPassword' => $user->password !== null,
                'isActive' => $user->is_active,
                'lastLoginAt' => $user->last_login_at?->toIso8601String(),
                'canEdit' => $this->canManage($request->user(), $user),
            ]);

        return Inertia::render('staff/Index', [
            'staff' => $staff,
            'store' => $store->only(['name', 'login_code']),
            'canAddManagers' => $request->user()?->hasPermission('staff.manage-managers') ?? false,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $storeId = $this->context->requireCurrentStoreId();
        $actor = $request->user();
        $roles = $actor?->hasPermission('staff.manage-managers') ? [User::ROLE_MANAGER, User::ROLE_CASHIER] : [User::ROLE_CASHIER];

        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'role' => ['required', Rule::in($roles)],
            'username' => [
                Rule::requiredIf(fn () => $request->input('role') === User::ROLE_MANAGER),
                'nullable', 'string', 'min:3', 'max:40', 'regex:/^[a-zA-Z0-9._-]+$/',
                Rule::unique('users', 'username')->where('account_id', $this->context->requireAccountId()),
            ],
            'phone' => ['nullable', 'digits:10', $this->uniquePhone()],
            'email' => ['nullable', 'email', 'max:255', new UniqueLoginEmail],
            'password' => [Rule::requiredIf(fn () => $request->input('role') === User::ROLE_MANAGER), 'nullable', Password::min(8)],
            'passcode' => [
                Rule::requiredIf(fn () => $request->input('role') === User::ROLE_CASHIER),
                'nullable', 'string', 'regex:/^[A-Za-z0-9]{4}$/', $this->uniquePasscode($storeId),
            ],
        ], [
            'passcode.regex' => __('A passcode is exactly 4 letters or digits, like K7P4.'),
            'username.regex' => __('Use letters, digits, dots, dashes or underscores only.'),
        ]);

        DB::transaction(function () use ($data, $storeId): void {
            $user = User::query()->create([
                'name' => $data['name'],
                'role' => $data['role'],
                'username' => isset($data['username']) ? mb_strtolower($data['username']) : null,
                'phone' => $data['phone'] ?? null,
                'email' => isset($data['email']) ? mb_strtolower($data['email']) : null,
                'password' => $data['password'] ?? null,
                'passcode' => isset($data['passcode']) ? strtoupper($data['passcode']) : null,
            ]);

            $user->stores()->attach($storeId, ['account_id' => $user->account_id]);
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __(':name can now log in.', ['name' => $data['name']])]);

        return back();
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        $storeId = $this->context->requireCurrentStoreId();
        abort_unless($this->canManage($request->user(), $user), 403);
        abort_unless(DB::table('store_user')->where('store_id', $storeId)->where('user_id', $user->id)->exists(), 404);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'phone' => ['nullable', 'digits:10', $this->uniquePhone($user->id)],
            'is_active' => ['required', 'boolean'],
            'password' => ['nullable', Password::min(8)],
            'passcode' => ['nullable', 'string', 'regex:/^[A-Za-z0-9]{4}$/', $this->uniquePasscode($storeId, $user->id)],
            'remove_passcode' => ['sometimes', 'boolean'],
        ], [
            'passcode.regex' => __('A passcode is exactly 4 letters or digits, like K7P4.'),
        ]);

        if ($user->role === User::ROLE_CASHIER && ($data['remove_passcode'] ?? false)) {
            return back()->withErrors(['passcode' => __('A cashier needs a passcode to log in.')]);
        }

        $user->fill([
            'name' => $data['name'],
            'phone' => $data['phone'] ?? null,
            'is_active' => $data['is_active'],
        ]);

        if (! empty($data['password'])) {
            $user->password = $data['password'];
        }

        if (! empty($data['passcode'])) {
            $user->passcode = strtoupper($data['passcode']);
        } elseif ($data['remove_passcode'] ?? false) {
            $user->passcode = null;
        }

        $user->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Saved changes for :name.', ['name' => $user->name])]);

        return back();
    }

    /** Owners manage managers and cashiers; managers manage cashiers. Nobody edits owners here. */
    private function canManage(?User $actor, User $target): bool
    {
        if (! $actor || $target->isOwner() || $actor->id === $target->id) {
            return false;
        }

        return $target->role === User::ROLE_MANAGER
            ? $actor->hasPermission('staff.manage-managers')
            : $actor->hasPermission('staff.manage');
    }

    /** Passcodes are hashed, so uniqueness within the store is checked by trying each one. */
    private function uniquePasscode(string $storeId, ?int $ignoreUserId = null): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($storeId, $ignoreUserId): void {
            $code = strtoupper((string) $value);

            $clash = $this->context->runAsSystem(fn () => $this->logins->staffWithPasscode($storeId)
                ->reject(fn (User $u) => $u->id === $ignoreUserId)
                ->contains(fn (User $u) => Hash::check($code, (string) $u->passcode)));

            if ($clash) {
                $fail(__('Someone in this store already uses that passcode. Choose another.'));
            }
        };
    }

    /** Mobile numbers are owner logins, so they must be unique across all accounts. */
    private function uniquePhone(?int $ignoreUserId = null): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($ignoreUserId): void {
            $taken = $this->context->runAsSystem(fn () => User::query()
                ->where('phone', $value)
                ->when($ignoreUserId, fn ($q) => $q->whereKeyNot($ignoreUserId))
                ->exists());

            if ($taken) {
                $fail(__('This mobile number is already used by another login.'));
            }
        };
    }
}
