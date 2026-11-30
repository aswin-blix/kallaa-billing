<?php

namespace Tests\Feature;

use App\Http\Middleware\SetTenantContext;
use App\Models\DayClosing;
use App\Models\User;
use Tests\Concerns\BuildsStores;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * An owner sees every store, but a URL to a store document only opens in the store they are working in;
 * otherwise live figures for one store would be compared with, or applied to, another store's record.
 */
class CurrentStoreBindingTest extends TestCase
{
    use BuildsStores, RefreshDatabase;

    public function test_day_closings_and_counters_open_only_in_their_own_store(): void
    {
        $first = $this->storeWithLicence(['name' => 'A Store']);
        $second = $this->storeWithLicence(['name' => 'B Store', 'account_id' => $first->account_id]);
        $owner = User::factory()->create(['account_id' => $first->account_id, 'role' => User::ROLE_OWNER]);
        $counter = $this->counter($second, key: '0190f3a2-0000-7000-8000-000000000031');

        $this->actingAs($owner)->withSession([SetTenantContext::SESSION_STORE => $second->id])
            ->post(route('day-closing.store'), ['closing_date' => now('Asia/Kolkata')->subDay()->toDateString(), 'counted_cash' => '0', 'handed_over' => '0'])
            ->assertSessionHasNoErrors();
        $closing = $this->asSystem(fn () => DayClosing::query()->sole());

        $inSecond = [SetTenantContext::SESSION_STORE => $second->id];
        $this->withSession($inSecond)->get(route('day-closing.show', $closing))->assertOk();
        $this->withSession($inSecond)->put(route('counters.rename', $counter), ['name' => 'Front desk'])->assertSessionHasNoErrors();

        $inFirst = [SetTenantContext::SESSION_STORE => $first->id];
        $this->withSession($inFirst)->get(route('day-closing.show', $closing))->assertNotFound();
        $this->withSession($inFirst)->delete(route('day-closing.destroy', $closing))->assertNotFound();
        $this->withSession($inFirst)->put(route('counters.rename', $counter), ['name' => 'Moved'])->assertNotFound();
        $this->withSession($inFirst)->delete(route('counters.destroy', $counter))->assertNotFound();

        $this->assertNotNull($this->asSystem(fn () => $closing->fresh()));
        $this->assertSame('Front desk', $this->asSystem(fn () => $counter->fresh()?->name));
    }
}
