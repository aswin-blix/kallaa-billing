<?php

namespace Tests\Feature\Auth;

use App\Http\Middleware\EnsureDeviceKey;
use App\Http\Middleware\SetTenantContext;
use App\Models\Account;
use App\Models\User;
use App\Support\Counters\CounterDevices;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\BuildsStores;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

class StoreLoginTest extends TestCase
{
    use BuildsStores, RefreshDatabase;

    public function test_owner_can_log_in_with_mobile_number(): void
    {
        $store = $this->storeWithLicence();
        User::factory()->create(['account_id' => $store->account_id, 'phone' => '9840012345']);

        $this->post(route('login.store'), ['email' => '+91 98400 12345', 'password' => 'password'])
            ->assertRedirect(route('dashboard'));

        $this->assertAuthenticated();
    }

    public function test_manager_logs_in_with_store_code_username_and_password(): void
    {
        $store = $this->storeWithLicence(['login_code' => 'SKS1']);
        $manager = $this->staffMember($store, User::ROLE_MANAGER, ['username' => 'ravi']);

        $this->post(route('login.staff'), ['store_code' => 'sks1', 'username' => 'Ravi', 'password' => 'password'])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas(SetTenantContext::SESSION_STORE, $store->id);

        $this->assertAuthenticatedAs($manager);
    }

    public function test_manager_cannot_use_another_stores_code(): void
    {
        $mine = $this->storeWithLicence(['login_code' => 'MINE1']);
        $other = $this->storeWithLicence(['login_code' => 'OTHER', 'account_id' => $mine->account_id]);
        $this->staffMember($mine, User::ROLE_MANAGER, ['username' => 'ravi']);

        $this->post(route('login.staff'), ['store_code' => $other->login_code, 'username' => 'ravi', 'password' => 'password'])
            ->assertSessionHasErrors('username');

        $this->assertGuest();
    }

    public function test_an_unknown_store_or_username_costs_one_hash_check_like_a_wrong_password(): void
    {
        $store = $this->storeWithLicence(['login_code' => 'SKS1']);
        $this->staffMember($store, User::ROLE_MANAGER, ['username' => 'ravi']);
        Hash::spy();

        $this->post(route('login.staff'), ['store_code' => 'SKS1', 'username' => 'nobody', 'password' => 'password'])->assertSessionHasErrors('username');
        $this->post(route('login.staff'), ['store_code' => 'NOPE', 'username' => 'ravi', 'password' => 'password'])->assertSessionHasErrors('username');
        $this->post(route('login.staff'), ['store_code' => 'SKS1', 'username' => 'ravi', 'password' => 'wrong'])->assertSessionHasErrors('username');

        Hash::shouldHaveReceived('check')->times(3);
    }

    public function test_staff_login_locks_after_five_wrong_passwords(): void
    {
        $store = $this->storeWithLicence(['login_code' => 'SKS1']);
        $this->staffMember($store, User::ROLE_MANAGER, ['username' => 'ravi']);

        foreach (range(1, 5) as $ignored) {
            $this->post(route('login.staff'), ['store_code' => 'SKS1', 'username' => 'ravi', 'password' => 'wrong']);
        }

        $this->post(route('login.staff'), ['store_code' => 'SKS1', 'username' => 'ravi', 'password' => 'password'])
            ->assertSessionHasErrors(['username' => __('Too many tries. Wait :minutes minutes and try again.', ['minutes' => 5])]);
        $this->assertGuest();
    }

    public function test_a_suspended_account_cannot_log_in_by_staff_login_or_passcode(): void
    {
        $store = $this->storeWithLicence(['login_code' => 'SKS1']);
        $manager = $this->staffMember($store, User::ROLE_MANAGER, ['username' => 'ravi']);
        $this->staffMember($store, User::ROLE_CASHIER, ['passcode' => 'K7P4']);
        $this->counter($store, key: $key = '0190f3a2-0000-7000-8000-000000000041');
        $this->asSystem(fn () => Account::query()->whereKey($store->account_id)->update(['status' => 'suspended']));

        $this->post(route('login.staff'), ['store_code' => 'SKS1', 'username' => 'ravi', 'password' => 'password']);
        $this->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();

        $this->withCookie(EnsureDeviceKey::COOKIE, $key)->post(route('login.passcode'), ['passcode' => 'K7P4']);
        $this->withCookie(EnsureDeviceKey::COOKIE, $key)->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertNotNull($manager);
    }

    public function test_username_from_another_account_does_not_work(): void
    {
        $store = $this->storeWithLicence(['login_code' => 'SKS1']);
        $elsewhere = $this->storeWithLicence();
        $this->staffMember($elsewhere, User::ROLE_MANAGER, ['username' => 'ravi']);

        $this->post(route('login.staff'), ['store_code' => 'SKS1', 'username' => 'ravi', 'password' => 'password'])
            ->assertSessionHasErrors('username');

        $this->assertGuest();
    }

    public function test_cashier_logs_in_with_passcode_on_an_approved_counter(): void
    {
        $store = $this->storeWithLicence();
        $cashier = $this->staffMember($store, User::ROLE_CASHIER, ['passcode' => 'K7P4']);
        $device = $this->counter($store, key: $key = '0190f3a2-0000-7000-8000-000000000001');

        $this->withCookie(EnsureDeviceKey::COOKIE, $key)
            ->post(route('login.passcode'), ['passcode' => 'k7p4'])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas(SetTenantContext::SESSION_COUNTER, $device->id);

        $this->assertAuthenticatedAs($cashier);
    }

    public function test_passcode_does_not_work_on_an_unapproved_browser(): void
    {
        $store = $this->storeWithLicence();
        $this->staffMember($store, User::ROLE_CASHIER, ['passcode' => 'K7P4']);
        $this->counter($store, 'pending', key: $key = '0190f3a2-0000-7000-8000-000000000002');

        $this->withCookie(EnsureDeviceKey::COOKIE, $key)
            ->post(route('login.passcode'), ['passcode' => 'K7P4'])
            ->assertSessionHasErrors('passcode');

        $this->assertGuest();
    }

    public function test_passcode_of_another_stores_cashier_is_rejected(): void
    {
        $store = $this->storeWithLicence();
        $other = $this->storeWithLicence(['account_id' => $store->account_id]);
        $this->staffMember($other, User::ROLE_CASHIER, ['passcode' => 'K7P4']);
        $this->counter($store, key: $key = '0190f3a2-0000-7000-8000-000000000003');

        $this->withCookie(EnsureDeviceKey::COOKIE, $key)
            ->post(route('login.passcode'), ['passcode' => 'K7P4'])
            ->assertSessionHasErrors('passcode');

        $this->assertGuest();
    }

    public function test_counter_locks_after_five_wrong_passcodes(): void
    {
        $store = $this->storeWithLicence();
        $this->staffMember($store, User::ROLE_CASHIER, ['passcode' => 'K7P4']);
        $this->counter($store, key: $key = '0190f3a2-0000-7000-8000-000000000004');

        foreach (range(1, 5) as $ignored) {
            $this->withCookie(EnsureDeviceKey::COOKIE, $key)->post(route('login.passcode'), ['passcode' => 'XXXX']);
        }

        $this->withCookie(EnsureDeviceKey::COOKIE, $key)
            ->post(route('login.passcode'), ['passcode' => 'K7P4'])
            ->assertSessionHasErrors(['passcode' => __('Too many tries. Wait :minutes minutes and try again.', ['minutes' => 5])]);

        $this->assertGuest();
    }

    public function test_a_passcode_login_can_only_bill_whatever_the_role(): void
    {
        $store = $this->storeWithLicence();
        $other = $this->storeWithLicence(['account_id' => $store->account_id]);
        $manager = $this->staffMember($store, User::ROLE_MANAGER, ['passcode' => 'M4N4', 'username' => 'mani']);
        $this->asSystem(fn () => $manager->stores()->attach($other->id, ['account_id' => $store->account_id]));
        $this->counter($store, key: $key = '0190f3a2-0000-7000-8000-000000000011');

        $this->withCookie(EnsureDeviceKey::COOKIE, $key)->post(route('login.passcode'), ['passcode' => 'M4N4']);
        $this->assertAuthenticatedAs($manager);

        $this->get(route('dashboard'))->assertOk()->assertInertia(fn ($page) => $page
            ->where('auth.permissions', ['billing.use'])
            ->has('tenant.stores', 1));
        $this->get(route('staff.index'))->assertForbidden();
        $this->get(route('reports.index'))->assertForbidden();

        // The same person with their full login keeps their manager rights.
        $this->post(route('logout'));
        $this->post(route('login.staff'), ['store_code' => $store->login_code, 'username' => 'mani', 'password' => 'password'])->assertSessionHasNoErrors();
        $this->get(route('staff.index'))->assertOk();
        $this->get(route('dashboard'))->assertInertia(fn ($page) => $page->has('tenant.stores', 2));
    }

    public function test_wrong_passcodes_across_counters_lock_the_whole_store(): void
    {
        $store = $this->storeWithLicence(maxDevices: 10);
        $this->staffMember($store, User::ROLE_CASHIER, ['passcode' => 'K7P4']);

        foreach (range(1, 5) as $n) {
            $this->counter($store, key: $key = sprintf('0190f3a2-0000-7000-8000-0000000001%02d', $n), code: chr(64 + $n));
            foreach (range(1, 4) as $ignored) {
                $this->withCookie(EnsureDeviceKey::COOKIE, $key)->post(route('login.passcode'), ['passcode' => 'XXXX']);
            }
        }

        $this->counter($store, key: $fresh = '0190f3a2-0000-7000-8000-000000000199', code: 'F');
        $this->withCookie(EnsureDeviceKey::COOKIE, $fresh)
            ->post(route('login.passcode'), ['passcode' => 'K7P4'])
            ->assertSessionHasErrors(['passcode' => __('Too many tries. Wait :minutes minutes and try again.', ['minutes' => 5])]);
        $this->assertGuest();
    }

    public function test_expired_licence_blocks_counter_login(): void
    {
        $store = $this->storeWithLicence(daysLeft: -1);
        $this->staffMember($store, User::ROLE_CASHIER, ['passcode' => 'K7P4']);
        $this->counter($store, key: $key = '0190f3a2-0000-7000-8000-000000000005');

        $this->withCookie(EnsureDeviceKey::COOKIE, $key)
            ->post(route('login.passcode'), ['passcode' => 'K7P4'])
            ->assertSessionHasErrors('passcode');

        $this->assertGuest();
    }

    public function test_removing_a_counter_signs_out_whoever_is_using_it(): void
    {
        $store = $this->storeWithLicence();
        $cashier = $this->staffMember($store, User::ROLE_CASHIER, ['passcode' => 'K7P4']);
        $device = $this->counter($store, key: $key = '0190f3a2-0000-7000-8000-000000000006');

        $this->withCookie(EnsureDeviceKey::COOKIE, $key)->post(route('login.passcode'), ['passcode' => 'K7P4']);
        $this->assertAuthenticatedAs($cashier);

        $this->asSystem(fn () => $device->update(['status' => 'revoked']));

        $this->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_a_counter_session_only_works_in_its_own_browser(): void
    {
        $store = $this->storeWithLicence();
        $cashier = $this->staffMember($store, User::ROLE_CASHIER, ['passcode' => 'K7P4']);
        $this->counter($store, key: $key = '0190f3a2-0000-7000-8000-000000000021');

        $this->withCookie(EnsureDeviceKey::COOKIE, $key)->post(route('login.passcode'), ['passcode' => 'K7P4']);
        $this->withCookie(EnsureDeviceKey::COOKIE, $key)->get(route('dashboard'))->assertOk();
        $this->assertAuthenticatedAs($cashier);

        // The session cookie copied to another browser (another device key) is signed out.
        $this->withCookie(EnsureDeviceKey::COOKIE, '0190f3a2-0000-7000-8000-000000000022')->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_approving_a_removed_counter_again_does_not_bring_old_sessions_back(): void
    {
        $store = $this->storeWithLicence();
        $manager = $this->staffMember($store, User::ROLE_MANAGER);
        $this->staffMember($store, User::ROLE_CASHIER, ['passcode' => 'K7P4']);
        $device = $this->counter($store, key: $key = '0190f3a2-0000-7000-8000-000000000023');
        $this->asSystem(fn () => $device->update(['approved_at' => now()->subDay()]));

        $this->withCookie(EnsureDeviceKey::COOKIE, $key)->post(route('login.passcode'), ['passcode' => 'K7P4']);
        $cashierSession = session()->all();
        $this->flushSession();

        // A removed counter can't simply be approved again from the list.
        $this->asSystem(fn () => $device->update(['status' => 'revoked']));
        $this->actingAs($manager)->post(route('counters.approve', $device))->assertStatus(422);

        // The browser asks again and is approved, but the old cashier session stays signed out.
        $this->asSystem(fn () => $device->update(['status' => 'pending', 'approved_at' => null]));
        $this->actingAs($manager)->post(route('counters.approve', $device))->assertSessionHasNoErrors();
        $this->assertSame('approved', $this->asSystem(fn () => $device->fresh()?->status));

        auth()->logout();
        $this->withSession($cashierSession)->withCookie(EnsureDeviceKey::COOKIE, $key)->get(route('dashboard'))->assertRedirect(route('login'));
    }

    public function test_switched_off_staff_cannot_log_in(): void
    {
        $store = $this->storeWithLicence(['login_code' => 'SKS1']);
        $this->staffMember($store, User::ROLE_MANAGER, ['username' => 'ravi', 'is_active' => false]);

        $this->post(route('login.staff'), ['store_code' => 'SKS1', 'username' => 'ravi', 'password' => 'password'])
            ->assertSessionHasErrors('username');
    }

    public function test_a_browser_can_ask_to_become_a_counter(): void
    {
        $store = $this->storeWithLicence(['login_code' => 'SKS1']);

        $this->withCookie(EnsureDeviceKey::COOKIE, $key = '0190f3a2-0000-7000-8000-000000000007')
            ->post(route('counter-requests.store'), ['store_code' => 'sks1', 'counter_name' => 'Front desk'])
            ->assertSessionHasNoErrors();

        $device = $this->asSystem(fn () => $store->devices()->first());
        $this->assertSame('pending', $device->status);
        $this->assertSame($key, $device->device_key);
        $this->assertNull($device->counter_code);
    }

    public function test_counter_request_with_unknown_store_code_is_rejected(): void
    {
        $this->post(route('counter-requests.store'), ['store_code' => 'NOPE', 'counter_name' => 'Front desk'])
            ->assertSessionHasErrors('store_code');
    }

    public function test_counter_requests_give_nothing_away_and_cannot_flood_a_store(): void
    {
        $store = $this->storeWithLicence(['login_code' => 'SKS1']);
        $ask = fn (string $code) => $this->post(route('counter-requests.store'), ['store_code' => $code, 'counter_name' => 'Front desk']);

        // Fill the waiting list from fresh browsers (no device cookie each time).
        for ($i = 0; $i < CounterDevices::MAX_PENDING_PER_STORE; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => "10.0.0.{$i}"]);
            $ask('SKS1')->assertSessionHasNoErrors();
        }
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.1']);
        $full = $ask('SKS1')->assertSessionHasErrors('store_code');
        $unknown = $ask('NOPE')->assertSessionHasErrors('store_code');
        $this->assertSame(session('errors')->get('store_code'), $unknown->getSession()->get('errors')->get('store_code'));
        unset($full);

        // Requests nobody approved within a day are dropped and free their places.
        $this->asSystem(fn () => $store->devices()->update(['created_at' => now()->subHours(CounterDevices::PENDING_HOURS + 1)]));
        $ask('SKS1')->assertSessionHasNoErrors();
        $this->assertSame(1, $this->asSystem(fn () => $store->devices()->count()));

        // Per store code, whatever the address.
        for ($i = 0; $i < CounterDevices::REQUESTS_PER_CODE_PER_HOUR; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => "10.0.2.{$i}"]);
            $ask('SKS1');
        }
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.3.1']);
        $ask('SKS1')->assertStatus(429);
    }
}
