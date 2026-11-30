<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDeviceKey;
use App\Http\Middleware\SetTenantContext;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\BuildsStores;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

class CountersAndStaffTest extends TestCase
{
    use BuildsStores, RefreshDatabase;

    public function test_manager_approves_a_counter_and_it_gets_the_next_code(): void
    {
        $store = $this->storeWithLicence(maxDevices: 3);
        $manager = $this->staffMember($store, User::ROLE_MANAGER);
        $this->counter($store, code: 'A');
        $pending = $this->counter($store, 'pending');

        $this->actingAs($manager)->post(route('counters.approve', $pending->id))->assertRedirect();

        $pending = $this->asSystem(fn () => $pending->fresh());
        $this->assertSame('approved', $pending->status);
        $this->assertSame('B', $pending->counter_code);
    }

    public function test_approval_stops_at_the_licence_limit(): void
    {
        $store = $this->storeWithLicence(maxDevices: 1);
        $manager = $this->staffMember($store, User::ROLE_MANAGER);
        $this->counter($store, code: 'A');
        $pending = $this->counter($store, 'pending');

        $this->actingAs($manager)->post(route('counters.approve', $pending->id))->assertSessionHasErrors('device');

        $this->assertSame('pending', $this->asSystem(fn () => $pending->fresh()->status));
    }

    public function test_revoked_codes_are_never_reused(): void
    {
        $store = $this->storeWithLicence(maxDevices: 2);
        $manager = $this->staffMember($store, User::ROLE_MANAGER);
        $old = $this->counter($store, code: 'A');
        $pending = $this->counter($store, 'pending');

        $this->actingAs($manager)->delete(route('counters.destroy', $old->id));
        $this->actingAs($manager)->post(route('counters.approve', $pending->id));

        $this->assertSame('revoked', $this->asSystem(fn () => $old->fresh()->status));
        $this->assertSame('B', $this->asSystem(fn () => $pending->fresh()->counter_code));
    }

    public function test_manager_cannot_touch_another_stores_counter(): void
    {
        $store = $this->storeWithLicence();
        $other = $this->storeWithLicence(['account_id' => $store->account_id]);
        $manager = $this->staffMember($store, User::ROLE_MANAGER);
        $theirs = $this->counter($other, 'pending');

        $this->actingAs($manager)->post(route('counters.approve', $theirs->id))->assertNotFound();
        $this->actingAs($manager)->delete(route('counters.destroy', $theirs->id))->assertNotFound();
    }

    public function test_manager_registers_the_browser_they_are_using(): void
    {
        $store = $this->storeWithLicence();
        $manager = $this->staffMember($store, User::ROLE_MANAGER);

        $this->actingAs($manager)
            ->withCookie(EnsureDeviceKey::COOKIE, $key = '0190f3a2-0000-7000-8000-0000000000aa')
            ->post(route('counters.register-this-browser'), ['name' => 'Main counter'])
            ->assertRedirect();

        $device = $this->asSystem(fn () => $store->devices()->first());
        $this->assertSame($key, $device->device_key);
        $this->assertSame('approved', $device->status);
        $this->assertSame('A', $device->counter_code);
    }

    public function test_cashiers_cannot_open_staff_or_counter_pages(): void
    {
        $store = $this->storeWithLicence();
        $cashier = $this->staffMember($store, User::ROLE_CASHIER, ['passcode' => 'K7P4']);

        $this->actingAs($cashier)->get(route('staff.index'))->assertForbidden();
        $this->actingAs($cashier)->get(route('counters.index'))->assertForbidden();
    }

    public function test_manager_adds_a_cashier_with_a_passcode(): void
    {
        $store = $this->storeWithLicence();
        $manager = $this->staffMember($store, User::ROLE_MANAGER);

        $this->actingAs($manager)->post(route('staff.store'), [
            'name' => 'Kumar',
            'role' => User::ROLE_CASHIER,
            'passcode' => 'k7p4',
        ])->assertSessionHasNoErrors();

        $kumar = $this->asSystem(fn () => User::query()->where('name', 'Kumar')->firstOrFail());
        $this->assertSame($store->account_id, $kumar->account_id);
        $this->assertTrue(Hash::check('K7P4', $kumar->passcode));
        $this->assertTrue($this->asSystem(fn () => $kumar->stores()->whereKey($store->id)->exists()));
    }

    public function test_passcodes_must_be_unique_within_a_store(): void
    {
        $store = $this->storeWithLicence();
        $manager = $this->staffMember($store, User::ROLE_MANAGER);
        $this->staffMember($store, User::ROLE_CASHIER, ['passcode' => 'K7P4']);

        $this->actingAs($manager)->post(route('staff.store'), [
            'name' => 'Second',
            'role' => User::ROLE_CASHIER,
            'passcode' => 'K7P4',
        ])->assertSessionHasErrors('passcode');
    }

    public function test_the_same_passcode_is_fine_in_another_store(): void
    {
        $store = $this->storeWithLicence();
        $other = $this->storeWithLicence(['account_id' => $store->account_id]);
        $manager = $this->staffMember($store, User::ROLE_MANAGER);
        $this->staffMember($other, User::ROLE_CASHIER, ['passcode' => 'K7P4']);

        $this->actingAs($manager)->post(route('staff.store'), [
            'name' => 'Kumar',
            'role' => User::ROLE_CASHIER,
            'passcode' => 'K7P4',
        ])->assertSessionHasNoErrors();
    }

    public function test_managers_cannot_create_managers_but_owners_can(): void
    {
        $store = $this->storeWithLicence();
        $manager = $this->staffMember($store, User::ROLE_MANAGER);
        $owner = User::factory()->create(['account_id' => $store->account_id, 'role' => User::ROLE_OWNER]);
        $payload = ['name' => 'Meena', 'role' => User::ROLE_MANAGER, 'username' => 'meena', 'password' => 'secret-pass-1'];

        $this->actingAs($manager)->post(route('staff.store'), $payload)->assertSessionHasErrors('role');
        $this->actingAs($owner)->post(route('staff.store'), $payload)->assertSessionHasNoErrors();
    }

    public function test_a_manager_cannot_change_the_owner_or_another_manager(): void
    {
        $store = $this->storeWithLicence();
        $manager = $this->staffMember($store, User::ROLE_MANAGER);
        $colleague = $this->staffMember($store, User::ROLE_MANAGER);
        $owner = User::factory()->create(['account_id' => $store->account_id, 'role' => User::ROLE_OWNER]);

        foreach ([$colleague, $owner] as $target) {
            $response = $this->actingAs($manager)->withSession([SetTenantContext::SESSION_STORE => $store->id])
                ->put(route('staff.update', $target->id), ['name' => 'Changed', 'is_active' => false]);
            $this->assertContains($response->status(), [403, 404], 'a manager must not edit '.$target->role);
            $this->assertTrue((bool) $this->asSystem(fn () => $target->fresh()?->is_active));
        }
    }

    public function test_manager_cannot_edit_staff_of_another_store_in_the_same_account(): void
    {
        $store = $this->storeWithLicence();
        $other = $this->storeWithLicence(['account_id' => $store->account_id]);
        $manager = $this->staffMember($store, User::ROLE_MANAGER);
        $theirCashier = $this->staffMember($other, User::ROLE_CASHIER, ['passcode' => 'Q1W2']);

        $this->actingAs($manager)
            ->withSession([SetTenantContext::SESSION_STORE => $store->id])
            ->put(route('staff.update', $theirCashier->id), ['name' => 'Hacked', 'is_active' => false])
            ->assertNotFound();
    }

    public function test_switching_off_a_cashier_ends_their_session(): void
    {
        $store = $this->storeWithLicence();
        $cashier = $this->staffMember($store, User::ROLE_CASHIER, ['passcode' => 'K7P4']);
        $this->asSystem(fn () => $cashier->update(['is_active' => false]));

        $this->actingAs($cashier)->get(route('dashboard'))->assertRedirect(route('login'));
        $this->assertGuest();
    }
}
