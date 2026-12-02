<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\PlatformAuditLog;
use App\Models\Store;
use App\Models\User;
use App\Support\Admin\AccountProvisioner;
use App\Support\Admin\Audit;
use App\Support\Admin\StoreRules;
use App\Support\Business\BusinessType;
use App\Support\Catalogue\AccountDefaults;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

/** Customer accounts: list, set up, edit, suspend, owner logins. */
class AccountController extends Controller
{
    public function __construct(
        private readonly AccountProvisioner $provisioner,
        private readonly Audit $audit,
    ) {}

    public function index(Request $request): Response
    {
        $search = trim((string) $request->query('search', ''));
        $status = in_array($request->query('status'), ['active', 'suspended'], true) ? $request->query('status') : null;

        $accounts = Account::query()
            ->withCount('stores')
            ->with(['users' => fn ($q) => $q->where('role', User::ROLE_OWNER)->orderBy('id')->select('id', 'account_id', 'name', 'email', 'phone')])
            ->addSelect(['next_expiry' => DB::table('licences')->whereColumn('licences.account_id', 'accounts.id')->selectRaw('min(expires_on)')])
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w
                ->where('name', 'ilike', "%{$search}%")
                ->orWhere('contact_phone', 'ilike', "%{$search}%")
                ->orWhere('contact_email', 'ilike', "%{$search}%")
                ->orWhereIn('id', Store::query()->where('login_code', 'ilike', "%{$search}%")->select('account_id'))))
            ->when($status, fn ($q, $s) => $q->where('status', $s))
            ->orderBy('name')
            ->paginate(30)
            ->withQueryString()
            ->through(fn (Account $a) => [
                'id' => $a->id,
                'name' => $a->name,
                'contact_name' => $a->contact_name,
                'contact_phone' => $a->contact_phone,
                'status' => $a->status,
                'stores' => $a->getAttribute('stores_count'),
                'owner' => $a->users->first()?->only(['name', 'email', 'phone']),
                'next_expiry' => $a->getAttribute('next_expiry'),
            ]);

        return Inertia::render('admin/accounts/Index', [
            'accounts' => $accounts,
            'filters' => ['search' => $search, 'status' => $status],
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('admin/accounts/Create', [
            'businessTypes' => BusinessType::options(),
            'plans' => StoreRules::PLANS,
            'months' => StoreRules::MONTHS,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'account.name' => ['required', 'string', 'max:120'],
            'account.contact_name' => ['nullable', 'string', 'max:120'],
            'account.contact_email' => ['nullable', 'email', 'max:160'],
            'account.contact_phone' => ['nullable', 'string', 'max:20'],
            'account.business_type' => ['nullable', Rule::in(BusinessType::keys())],
            ...StoreRules::store('store.', null),
            'owner.name' => ['required', 'string', 'max:120'],
            'owner.email' => ['required', 'email', 'max:160', Rule::unique('users', 'email')],
            'owner.phone' => ['nullable', 'regex:/^[6-9][0-9]{9}$/', Rule::unique('users', 'phone')],
            'owner.password' => ['required', 'string', Password::min(8)],
            ...StoreRules::licence(),
        ], [
            ...StoreRules::messages('store.'),
            'owner.email.unique' => __('Someone already logs in with this email.'),
            'owner.phone.unique' => __('Someone already logs in with this mobile number.'),
            'owner.phone.regex' => __('Enter a 10-digit mobile number.'),
        ], StoreRules::attributes('store.'));

        $account = $this->provisioner->create(
            $data['account'],
            $data['store'],
            ['name' => $data['owner']['name'], 'email' => $data['owner']['email'], 'phone' => $data['owner']['phone'] ?? null, 'password' => $data['owner']['password']],
            ['plan' => $data['licence']['plan'], 'months' => (int) $data['licence']['months'], 'max_devices' => (int) $data['licence']['max_devices']],
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __(':name is ready. The owner can log in now.', ['name' => $account->name])]);

        return redirect()->route('admin.accounts.show', $account);
    }

    public function show(Account $account): Response
    {
        $account->load([
            'stores' => fn ($q) => $q->orderBy('name'),
            'stores.licence',
            'users' => fn ($q) => $q->where('role', User::ROLE_OWNER)->orderBy('name'),
        ]);
        $counters = DB::table('devices')->where('account_id', $account->id)->where('status', 'approved')
            ->groupBy('store_id')->selectRaw('store_id, count(*) as n')->pluck('n', 'store_id');
        $staff = DB::table('users')->where('account_id', $account->id)->where('is_active', true)->count();

        return Inertia::render('admin/accounts/Show', [
            'account' => [
                ...$account->only(['id', 'name', 'contact_name', 'contact_email', 'contact_phone', 'status', 'business_type']),
                'created_at' => $account->created_at?->toIso8601String(),
                'staff' => $staff,
            ],
            'stores' => $account->stores->map(fn (Store $s) => [
                'id' => $s->id,
                'name' => $s->name,
                'city' => $s->city,
                'login_code' => $s->login_code,
                'invoice_prefix' => $s->invoice_prefix,
                'is_active' => $s->is_active,
                'counters' => (int) ($counters[$s->id] ?? 0),
                'licence' => $s->licence ? [
                    'plan' => $s->licence->plan,
                    'expires_on' => $s->licence->expires_on->toDateString(),
                    'days_left' => $s->licence->daysLeft(),
                    'max_devices' => $s->licence->max_devices,
                    'status' => $s->licence->status,
                ] : null,
            ]),
            'owners' => $account->users->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'phone' => $u->phone,
                'is_active' => $u->is_active,
                'last_login_at' => $u->last_login_at?->toIso8601String(),
            ]),
            'businessTypes' => BusinessType::options(),
            'audit' => OverviewController::auditRows(PlatformAuditLog::query()->where('account_id', $account->id)->latest('created_at')->limit(30)),
            'plans' => StoreRules::PLANS,
            'months' => StoreRules::MONTHS,
        ]);
    }

    public function update(Request $request, Account $account): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'contact_name' => ['nullable', 'string', 'max:120'],
            'contact_email' => ['nullable', 'email', 'max:160'],
            'contact_phone' => ['nullable', 'string', 'max:20'],
            'business_type' => ['nullable', Rule::in(BusinessType::keys())],
        ]);

        $type = $data['business_type'] ?? null;
        unset($data['business_type']);
        $account->fill($data);
        $typeChanged = $type !== null && $type !== $account->business_type;
        if ($typeChanged) {
            $account->business_type = $type;
        }
        $changed = array_keys($account->getDirty());
        $account->save();
        if ($typeChanged) {
            BusinessType::apply($account, $type, app(AccountDefaults::class)); // adds the units that trade uses
        }
        if ($changed !== []) {
            $this->audit->record('account.updated', 'Account details changed: '.implode(', ', $changed), $account->id);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Saved.')]);

        return back();
    }

    public function status(Request $request, Account $account): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['active', 'suspended'])],
            'reason' => ['nullable', 'string', 'max:200'],
        ]);

        if ($account->status !== $data['status']) {
            $account->update(['status' => $data['status']]);
            $this->audit->record(
                $data['status'] === 'suspended' ? 'account.suspended' : 'account.reactivated',
                $data['status'] === 'suspended' ? "Account {$account->name} suspended" : "Account {$account->name} reactivated",
                $account->id,
                null,
                ['reason' => $data['reason'] ?? null],
            );
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $data['status'] === 'suspended'
            ? __('Account suspended. Its users are logged out on their next click.')
            : __('Account active again.')]);

        return back();
    }

    public function resetOwnerPassword(Request $request, Account $account, int $user): RedirectResponse
    {
        $data = $request->validate(['password' => ['required', 'string', Password::min(8)]]);

        /** @var User $owner */
        $owner = User::query()->where('account_id', $account->id)->where('role', User::ROLE_OWNER)->findOrFail($user);
        // The owner must choose their own password at the next login (EnsureOwnPassword).
        $owner->forceFill(['password' => $data['password'], 'password_reset_by_admin_at' => now()])->save();
        $this->audit->record('owner.password_reset', "Password reset for owner {$owner->name}", $account->id, null, ['user_id' => $owner->id]);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('New password set for :name. Share it with them privately; they must choose their own when they log in.', ['name' => $owner->name])]);

        return back();
    }
}
