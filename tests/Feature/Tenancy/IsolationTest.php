<?php

namespace Tests\Feature\Tenancy;

use App\Models\Licence;
use App\Models\Store;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * One account or store must never see or change another's rows, even when the
 * Eloquent scopes are skipped (raw queries), because PostgreSQL enforces it.
 */
class IsolationTest extends TestCase
{
    use RefreshDatabase;

    private TenantContext $context;

    protected function setUp(): void
    {
        parent::setUp();
        $this->context = app(TenantContext::class);
    }

    public function test_the_app_database_role_is_not_the_table_owner(): void
    {
        $owner = DB::selectOne("select tableowner from pg_tables where tablename = 'stores'")->tableowner;

        $this->assertNotSame(DB::selectOne('select current_user as u')->u, $owner);
        $this->assertTrue((bool) DB::selectOne("select relforcerowsecurity as f from pg_class where relname = 'stores'")->f);
    }

    public function test_the_context_refuses_a_database_without_row_level_security(): void
    {
        config(['database.connections.not_postgres' => ['driver' => 'sqlite', 'database' => ':memory:']]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Kallaa needs PostgreSQL');
        $this->context->apply(DB::connection('not_postgres'));
    }

    public function test_without_a_context_no_tenant_rows_are_visible(): void
    {
        Store::factory()->count(2)->create();

        $this->assertSame(0, Store::query()->count());
        $this->assertSame(0, DB::table('stores')->count(), 'Row-level security must hide rows from raw queries too.');
    }

    public function test_an_account_sees_only_its_own_stores_even_with_raw_queries(): void
    {
        $mine = Store::factory()->create();
        $theirs = Store::factory()->create();

        $this->context->set($mine->account_id, [$mine->id], $mine->id);

        $this->assertSame([$mine->id], Store::query()->pluck('id')->all());
        $this->assertSame([$mine->id], DB::table('stores')->pluck('id')->all());
        $this->assertNull(DB::table('stores')->where('id', $theirs->id)->first());
    }

    public function test_writing_a_row_for_another_account_is_rejected_by_the_database(): void
    {
        $mine = Store::factory()->create();
        $theirs = Store::factory()->create();

        $this->context->set($mine->account_id, [$mine->id], $mine->id);

        $this->expectException(QueryException::class);

        DB::table('stores')->insert([
            'id' => (string) Str::uuid7(),
            'account_id' => $theirs->account_id,
            'login_code' => 'HACK1',
            'name' => 'Sneaky store',
            'invoice_prefix' => 'HK',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_updating_another_accounts_row_changes_nothing(): void
    {
        $mine = Store::factory()->create();
        $theirs = Store::factory()->create(['name' => 'Original']);

        $this->context->set($mine->account_id, [$mine->id], $mine->id);

        $affected = DB::table('stores')->where('id', $theirs->id)->update(['name' => 'Changed']);

        $this->assertSame(0, $affected);
        $this->assertSame('Original', $this->context->runAsSystem(fn () => Store::query()->find($theirs->id)->name));
    }

    public function test_store_tables_show_only_the_stores_in_the_login(): void
    {
        $first = Store::factory()->create();
        $second = Store::factory()->create(['account_id' => $first->account_id]);
        Licence::factory()->create(['store_id' => $first->id]);
        Licence::factory()->create(['store_id' => $second->id]);

        $this->context->set($first->account_id, [$first->id], $first->id);

        $this->assertSame(2, Store::query()->count(), 'Account tables show every store in the account.');
        $this->assertSame(1, Licence::query()->count());
        $this->assertSame(1, DB::table('licences')->count(), 'Row-level security limits store tables to the login\'s stores.');
    }

    public function test_eloquent_refuses_to_create_rows_for_a_store_outside_the_login(): void
    {
        $first = Store::factory()->create();
        $other = Store::factory()->create(['account_id' => $first->account_id]);

        $this->context->set($first->account_id, [$first->id], $first->id);

        $this->expectException(RuntimeException::class);

        Licence::query()->create([
            'store_id' => $other->id,
            'starts_on' => now(),
            'expires_on' => now()->addMonth(),
        ]);
    }

    public function test_new_rows_take_the_current_account_and_store(): void
    {
        $store = Store::factory()->create();
        $this->context->set($store->account_id, [$store->id], $store->id);

        $licence = Licence::query()->create(['starts_on' => now(), 'expires_on' => now()->addMonth()]);

        $this->assertSame($store->account_id, $licence->account_id);
        $this->assertSame($store->id, $licence->store_id);
    }

    public function test_context_is_cleared_after_a_system_task(): void
    {
        Store::factory()->create();

        $this->assertSame(1, $this->context->runAsSystem(fn () => DB::table('stores')->count()));
        $this->assertSame(0, DB::table('stores')->count());
    }

    public function test_an_owner_sees_every_store_and_a_manager_only_their_own(): void
    {
        $first = Store::factory()->create(['name' => 'A Store']);
        $second = Store::factory()->create(['account_id' => $first->account_id, 'name' => 'B Store']);

        $owner = User::factory()->create(['account_id' => $first->account_id, 'role' => User::ROLE_OWNER]);
        $manager = User::factory()->create(['account_id' => $first->account_id, 'role' => User::ROLE_MANAGER]);
        $this->context->runAsSystem(fn () => $manager->stores()->attach($second->id, ['account_id' => $first->account_id]));

        $this->actingAs($owner)->get(route('dashboard'))
            ->assertInertia(fn ($page) => $page->has('tenant.stores', 2)->where('tenant.currentStore.id', $first->id));

        $this->actingAs($manager)->get(route('dashboard'))
            ->assertInertia(fn ($page) => $page->has('tenant.stores', 1)->where('tenant.currentStore.id', $second->id));
    }

    public function test_store_login_codes_are_not_on_every_page_only_on_the_dashboard_for_managers(): void
    {
        $store = Store::factory()->create(['login_code' => 'SKS9']);
        $manager = User::factory()->create(['account_id' => $store->account_id, 'role' => User::ROLE_MANAGER]);
        $cashier = User::factory()->create(['account_id' => $store->account_id, 'role' => User::ROLE_CASHIER]);
        $this->context->runAsSystem(function () use ($store, $manager, $cashier) {
            $manager->stores()->attach($store->id, ['account_id' => $store->account_id]);
            $cashier->stores()->attach($store->id, ['account_id' => $store->account_id]);
        });

        $this->actingAs($cashier)->get(route('dashboard'))->assertInertia(fn ($page) => $page
            ->missing('tenant.currentStore.login_code')
            ->missing('tenant.stores.0.login_code')
            ->where('storeLoginCode', null));
        $this->actingAs($manager)->get(route('dashboard'))->assertInertia(fn ($page) => $page
            ->missing('tenant.currentStore.login_code')
            ->where('storeLoginCode', 'SKS9'));
    }

    public function test_a_user_cannot_switch_to_a_store_outside_their_login(): void
    {
        $first = Store::factory()->create();
        $foreign = Store::factory()->create();
        $owner = User::factory()->create(['account_id' => $first->account_id, 'role' => User::ROLE_OWNER]);

        $this->actingAs($owner)->post(route('stores.switch', $foreign->id))->assertNotFound();
    }
}
