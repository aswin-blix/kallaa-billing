<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Licence;
use App\Models\PaymentMethod;
use App\Models\PlatformAuditLog;
use App\Models\Store;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsShop;
use Tests\Concerns\BuildsStores;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

class AdminTest extends TestCase
{
    use BuildsShop, BuildsStores, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeShop(['name' => 'A Shop']);
        // is_platform_admin is not mass-assignable on purpose.
        $this->admin = $this->asSystem(function (): User {
            $admin = new User;
            $admin->forceFill([
                'name' => 'Platform Admin', 'email' => 'admin@kallaa.test', 'password' => 'password',
                'role' => User::ROLE_OWNER, 'is_platform_admin' => true, 'is_active' => true,
            ])->save();

            return $admin;
        });
    }

    /** Logged in as the admin with the password recently confirmed. */
    private function asAdmin(): self
    {
        return $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => time()]);
    }

    /** @return array<string, mixed> */
    private function newAccount(array $overrides = []): array
    {
        return array_replace_recursive([
            'account' => ['name' => 'Lakshmi Traders', 'contact_name' => 'Lakshmi', 'contact_phone' => '9876501234'],
            'store' => ['name' => 'Lakshmi Traders', 'login_code' => 'lkt1', 'invoice_prefix' => 'lt', 'city' => 'Salem', 'state_code' => '33'],
            'owner' => ['name' => 'Lakshmi', 'email' => 'Lakshmi@Example.com', 'phone' => '9876501234', 'password' => 'start-123'],
            'licence' => ['plan' => 'standard', 'months' => 12, 'max_devices' => 3],
        ], $overrides);
    }

    public function test_only_the_platform_admin_gets_in_and_the_admin_stays_out_of_shop_pages(): void
    {
        $this->get(route('admin.dashboard'))->assertRedirect(route('login'));
        $this->actingAs($this->shopUser(User::ROLE_OWNER))->get(route('admin.dashboard'))->assertForbidden();

        // The admin area asks for the password again.
        $this->actingAs($this->admin)->get(route('admin.dashboard'))->assertRedirect(route('password.confirm'));
        $this->asAdmin()->get(route('admin.dashboard'))->assertOk()->assertInertia(fn ($page) => $page->component('admin/Overview')->where('totals.accounts', 1));

        $this->asAdmin()->get(route('dashboard'))->assertRedirect(route('admin.dashboard'));
        $this->asAdmin()->get(route('stock.index'))->assertRedirect(route('admin.dashboard'));
    }

    public function test_setting_up_an_account_creates_store_licence_owner_and_defaults(): void
    {
        $this->asAdmin()->post(route('admin.accounts.store'), $this->newAccount())->assertSessionHasNoErrors()->assertRedirect();

        $account = $this->asSystem(fn () => Account::query()->where('name', 'Lakshmi Traders')->firstOrFail());
        $store = $this->asSystem(fn () => Store::query()->where('account_id', $account->id)->firstOrFail());
        $licence = $this->asSystem(fn () => Licence::query()->where('store_id', $store->id)->firstOrFail());
        $this->assertSame('LKT1', $store->login_code);
        $this->assertSame('LT', $store->invoice_prefix);
        $this->assertSame(now()->addMonthsNoOverflow(12)->toDateString(), $licence->expires_on->toDateString());
        $this->assertSame(3, $licence->max_devices);
        $this->assertSame(4, $this->asSystem(fn () => PaymentMethod::query()->where('account_id', $account->id)->count()));
        $this->assertTrue($this->asSystem(fn () => PlatformAuditLog::query()->where('action', 'account.created')->where('account_id', $account->id)->exists()));

        // The owner logs in straight away (email is stored lower-case).
        auth()->logout();
        $this->post(route('login.store'), ['email' => 'lakshmi@example.com', 'password' => 'start-123'])->assertRedirect(route('dashboard'));

        $this->asAdmin()->get(route('admin.accounts.show', $account))
            ->assertInertia(fn ($page) => $page->component('admin/accounts/Show')->has('stores', 1)->has('owners', 1)->has('audit', 1));
        $this->asAdmin()->get(route('admin.accounts.index', ['search' => 'lkt']))
            ->assertInertia(fn ($page) => $page->has('accounts.data', 1)->where('accounts.data.0.owner.email', 'lakshmi@example.com'));
    }

    public function test_after_an_admin_password_reset_the_owner_must_choose_their_own(): void
    {
        $this->asAdmin()->post(route('admin.accounts.store'), $this->newAccount())->assertSessionHasNoErrors();
        $account = $this->asSystem(fn () => Account::query()->where('name', 'Lakshmi Traders')->firstOrFail());
        $owner = $this->asSystem(fn () => User::query()->where('account_id', $account->id)->where('role', User::ROLE_OWNER)->firstOrFail());

        $this->asAdmin()->post(route('admin.accounts.owners.password', [$account, $owner->id]), ['password' => 'support-456'])->assertSessionHasNoErrors();
        $this->assertTrue($this->asSystem(fn () => PlatformAuditLog::query()->where('action', 'owner.password_reset')->exists()));

        // Whoever logs in with that password can do nothing until they choose their own.
        auth()->logout();
        $this->post(route('login.store'), ['email' => 'lakshmi@example.com', 'password' => 'support-456']);
        $this->get(route('dashboard'))->assertRedirect(route('own-password.edit'));
        $this->get(route('stock.index'))->assertRedirect(route('own-password.edit'));
        $this->get(route('own-password.edit'))->assertOk()->assertInertia(fn ($page) => $page->component('auth/ChooseOwnPassword')->has('resetOn'));

        $this->put(route('own-password.update'), ['password' => 'mine-789', 'password_confirmation' => 'nope'])->assertSessionHasErrors('password');
        $this->put(route('own-password.update'), ['password' => 'mine-789', 'password_confirmation' => 'mine-789'])->assertRedirect(route('dashboard'));
        $this->get(route('dashboard'))->assertOk();

        // The password support chose no longer works.
        auth()->logout();
        $this->post(route('login.store'), ['email' => 'lakshmi@example.com', 'password' => 'support-456'])->assertSessionHasErrors();
        $this->assertNull($this->asSystem(fn () => $owner->fresh()?->password_reset_by_admin_at));
    }

    public function test_codes_and_owner_logins_must_be_unique(): void
    {
        $taken = $this->shop->login_code;
        $this->asAdmin()->post(route('admin.accounts.store'), $this->newAccount([
            'store' => ['login_code' => $taken, 'invoice_prefix' => 'TOOLONG'],
            'owner' => ['email' => 'admin@kallaa.test', 'phone' => '12345'],
        ]))->assertSessionHasErrors(['store.login_code', 'store.invoice_prefix', 'owner.email', 'owner.phone']);
        $this->assertSame(1, $this->asSystem(fn () => Account::query()->count()));

        // A second store in an account can't reuse that account's bill prefix.
        $this->asAdmin()->post(route('admin.accounts.stores.store', $this->shop->account_id), [
            'store' => ['name' => 'Branch', 'login_code' => 'BRN9', 'invoice_prefix' => $this->shop->invoice_prefix],
            'licence' => ['plan' => 'standard', 'months' => 1, 'max_devices' => 1],
        ])->assertSessionHasErrors('store.invoice_prefix');
    }

    public function test_renewals_counters_and_suspending_a_licence(): void
    {
        $licence = fn () => $this->asSystem(fn () => Licence::query()->where('store_id', $this->shop->id)->firstOrFail());

        // Still running: the months are added to the current expiry.
        $before = $licence()->expires_on;
        $this->asAdmin()->post(route('admin.stores.renew', $this->shop), ['months' => 12, 'note' => 'Paid by UPI'])->assertSessionHasNoErrors();
        $this->assertSame($before->copy()->addMonthsNoOverflow(12)->toDateString(), $licence()->expires_on->toDateString());

        // Already expired: counted from today, so the shop doesn't pay for the gap.
        $this->asSystem(fn () => $licence()->update(['expires_on' => now()->subDays(10)->toDateString()]));
        $this->asAdmin()->post(route('admin.stores.renew', $this->shop), ['months' => 1])->assertSessionHasNoErrors();
        $this->assertSame(now()->addMonthNoOverflow()->toDateString(), $licence()->expires_on->toDateString());

        // The counter limit can't drop below counters already approved.
        $this->counter($this->shop, code: 'A');
        $this->counter($this->shop, code: 'B');
        $payload = ['plan' => 'premium', 'max_devices' => 1, 'expires_on' => $licence()->expires_on->toDateString(), 'status' => 'active'];
        $this->asAdmin()->put(route('admin.stores.licence', $this->shop), $payload)->assertSessionHasErrors('max_devices');
        // Saving other settings without an expiry date leaves the (renewed) expiry alone.
        $renewed = $licence()->expires_on->toDateString();
        $this->asAdmin()->put(route('admin.stores.licence', $this->shop), [...$payload, 'max_devices' => 4, 'expires_on' => null])->assertSessionHasNoErrors();
        $this->assertSame(4, $licence()->max_devices);
        $this->assertSame($renewed, $licence()->expires_on->toDateString());
        $this->assertSame('premium', $licence()->plan);

        // Suspended licence: the store's staff can't work.
        $this->asAdmin()->put(route('admin.stores.licence', $this->shop), [...$payload, 'max_devices' => 4, 'status' => 'suspended'])->assertSessionHasNoErrors();
        $this->actingAs($this->shopUser())->get(route('stock.index'))->assertRedirect(route('licence.inactive'));

        $actions = $this->asSystem(fn () => PlatformAuditLog::query()->where('store_id', $this->shop->id)->pluck('action')->all());
        $this->assertEqualsCanonicalizing(['licence.renewed', 'licence.renewed', 'licence.plan', 'licence.devices', 'licence.suspended'], $actions);
    }

    public function test_suspending_an_account_logs_its_users_out(): void
    {
        $manager = $this->shopUser();
        $this->actingAs($manager)->get(route('dashboard'))->assertOk();

        $this->asAdmin()->post(route('admin.accounts.status', $this->shop->account_id), ['status' => 'suspended', 'reason' => 'Unpaid'])->assertSessionHasNoErrors();
        $this->actingAs($manager)->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();

        $this->asAdmin()->post(route('admin.accounts.status', $this->shop->account_id), ['status' => 'active'])->assertSessionHasNoErrors();
        $this->actingAs($manager)->get(route('dashboard'))->assertOk();
    }

    public function test_store_edits_lock_the_prefix_once_bills_are_numbered_and_counters_can_be_revoked(): void
    {
        $payload = ['name' => 'A Shop', 'login_code' => $this->shop->login_code, 'invoice_prefix' => 'NEW', 'is_active' => true];
        $this->asAdmin()->put(route('admin.stores.update', $this->shop), $payload)->assertSessionHasNoErrors();
        $this->assertSame('NEW', $this->asSystem(fn () => $this->shop->fresh()?->invoice_prefix));

        $this->asSystem(fn () => DB::table('document_sequences')->insert([
            'id' => (string) Str::uuid7(), 'account_id' => $this->shop->account_id, 'store_id' => $this->shop->id,
            'doc_type' => 'sale', 'series' => 'A', 'fiscal_year' => '2627', 'next_number' => 2, 'created_at' => now(), 'updated_at' => now(),
        ]));
        $this->asAdmin()->put(route('admin.stores.update', $this->shop), [...$payload, 'invoice_prefix' => 'OLD'])->assertSessionHasErrors('invoice_prefix');

        $device = $this->counter($this->shop);
        $this->asAdmin()->post(route('admin.stores.devices.revoke', [$this->shop, $device->id]))->assertSessionHasNoErrors();
        $this->assertSame('revoked', $this->asSystem(fn () => $device->fresh()?->status));
    }

    public function test_shops_can_never_read_or_change_the_audit_log(): void
    {
        $this->asAdmin()->post(route('admin.stores.renew', $this->shop), ['months' => 1])->assertSessionHasNoErrors();
        $this->assertSame(1, $this->asSystem(fn () => PlatformAuditLog::query()->count()));

        $this->inShop($this->shop, fn () => $this->assertSame(0, DB::table('platform_audit_logs')->count()));

        // Even the system context can't rewrite history: the app role has no UPDATE.
        $this->expectException(QueryException::class);
        $this->asSystem(fn () => DB::table('platform_audit_logs')->update(['summary' => 'changed']));
    }
}
