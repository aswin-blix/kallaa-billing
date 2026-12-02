<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDeviceKey;
use App\Models\Customer;
use App\Models\PriceList;
use App\Models\PriceListItem;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use App\Support\Numbering\FiscalYear;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\BuildsShop;
use Tests\Concerns\BuildsStores;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/** Phase 12B: price lists (wholesale and dealer rates per customer). */
class PriceListsTest extends TestCase
{
    use BuildsShop, BuildsStores, RefreshDatabase;

    private string $deviceKey = '0190f3a2-0000-7000-8000-00000000b12b';

    private User $cashier;

    private User $manager;

    private Product $rice;

    private Product $oil;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-10 10:00:00');
        $this->makeShop();
        $this->counter($this->shop, key: $this->deviceKey, code: 'A');
        $this->cashier = $this->shopUser(User::ROLE_CASHIER);
        $this->manager = $this->shopUser();
        $this->rice = $this->stockedProduct(['name' => 'Rice', 'code' => 'RICE', 'selling_price' => '50', 'mrp' => '60', 'gst_rate' => '0'], '100');
        $this->oil = $this->stockedProduct(['name' => 'Oil', 'code' => 'OIL', 'selling_price' => '199', 'mrp' => '210', 'gst_rate' => '5'], '100');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param array<string, string> $fixed */
    private function list(string $name = 'Wholesale', string $pct = '10', array $fixed = [], bool $active = true): PriceList
    {
        return $this->asSystem(function () use ($name, $pct, $fixed, $active) {
            $list = PriceList::query()->create(['account_id' => $this->shop->account_id, 'name' => $name, 'discount_pct' => $pct, 'is_active' => $active]);
            foreach ($fixed as $productId => $price) {
                PriceListItem::query()->create(['account_id' => $this->shop->account_id, 'price_list_id' => $list->id, 'product_id' => $productId, 'price' => $price]);
            }

            return $list;
        });
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function bill(array $items, ?Customer $customer, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->cashier)->withCookie(EnsureDeviceKey::COOKIE, $this->deviceKey)->post(route('billing.store'), [
            'id' => (string) Str::uuid7(),
            'mode' => 'quick',
            'customer_id' => $customer?->id,
            'items' => $items,
            'payments' => [['payment_method_id' => $this->methodId('cash'), 'amount' => 100000]],
        ]);
    }

    private function lastSale(): Sale
    {
        return $this->asSystem(fn () => Sale::query()->withoutGlobalScopes()->with('items')->latest('created_at')->latest('id')->firstOrFail());
    }

    public function test_a_list_customer_is_billed_at_their_rates_by_themselves(): void
    {
        $list = $this->list('Wholesale', '10', [$this->oil->id => '180']);
        $customer = $this->shopCustomer(['price_list_id' => $list->id]);

        // The cashier sends no rate: the server fills the customer's rate.
        $this->bill([['product_id' => $this->rice->id, 'qty' => 2], ['product_id' => $this->oil->id, 'qty' => 1]], $customer)->assertSessionHasNoErrors();
        $sale = $this->lastSale();
        $this->assertSame('Wholesale', $sale->price_list_name);
        $rates = $sale->items->pluck('rate', 'product_id');
        $this->assertSame('45.00', (string) $rates[$this->rice->id], '10% below ₹50');
        $this->assertSame('180.00', (string) $rates[$this->oil->id], 'The fixed rate wins over the rule');

        // The same rates sent by the billing screen are accepted from a cashier.
        $this->bill([['product_id' => $this->rice->id, 'qty' => 1, 'rate' => '45'], ['product_id' => $this->oil->id, 'qty' => 1, 'rate' => '180']], $customer)->assertSessionHasNoErrors();

        // A walk-in customer pays the normal price, and a cashier can't give them the wholesale rate.
        $this->bill([['product_id' => $this->rice->id, 'qty' => 1]], null)->assertSessionHasNoErrors();
        $this->assertNull($this->lastSale()->price_list_name);
        $this->assertSame('50.00', (string) $this->lastSale()->items->first()?->rate);
        $this->bill([['product_id' => $this->rice->id, 'qty' => 1, 'rate' => '45']], null)->assertSessionHasErrors('items.0.rate');

        // Nor charge a list customer the normal price behind the list's back.
        $this->bill([['product_id' => $this->rice->id, 'qty' => 1, 'rate' => '50']], $customer)->assertSessionHasErrors('items.0.rate');

        // A manager may still type a different rate.
        $this->bill([['product_id' => $this->rice->id, 'qty' => 1, 'rate' => '47']], $customer, $this->manager)->assertSessionHasNoErrors();
    }

    public function test_a_switched_off_list_means_normal_prices(): void
    {
        $list = $this->list('Dealer', '20', active: false);
        $customer = $this->shopCustomer(['price_list_id' => $list->id]);

        $this->bill([['product_id' => $this->rice->id, 'qty' => 1]], $customer)->assertSessionHasNoErrors();
        $this->assertSame('50.00', (string) $this->lastSale()->items->first()?->rate);
        $this->assertNull($this->lastSale()->price_list_name);
        $this->actingAs($this->cashier)->getJson(route('billing.price-list', $list))->assertOk()->assertJsonPath('data', null);
    }

    public function test_the_billing_screen_gets_the_lists_online_and_offline(): void
    {
        $list = $this->list('Wholesale', '7.5', [$this->oil->id => '180']);
        $this->list('Old', '5', active: false);
        $customer = $this->shopCustomer(['price_list_id' => $list->id]);

        $this->actingAs($this->cashier)->getJson(route('billing.customers', ['q' => 'Meena']))
            ->assertJsonPath('data.0.price_list_id', $list->id);
        $this->actingAs($this->cashier)->getJson(route('billing.price-list', $list))
            ->assertJsonPath('data.name', 'Wholesale')
            ->assertJsonPath('data.discount_pct', '7.50')
            ->assertJsonPath("data.prices.{$this->oil->id}", '180.00');

        $this->actingAs($this->cashier)->withCredentials()->withCookie(EnsureDeviceKey::COOKIE, $this->deviceKey)->getJson(route('billing.catalogue'))
            ->assertOk()
            ->assertJsonCount(1, 'priceLists')
            ->assertJsonPath('priceLists.0.id', $list->id)
            ->assertJsonPath("priceLists.0.prices.{$this->oil->id}", '180.00')
            ->assertJsonPath('customers.0.id', $customer->id)
            ->assertJsonPath('customers.0.price_list_id', $list->id);

        // Another account's list is not found.
        $other = $this->storeWithLicence();
        $theirs = $this->asSystem(fn () => PriceList::query()->create(['account_id' => $other->account_id, 'name' => 'Theirs', 'discount_pct' => '50']));
        $this->actingAs($this->cashier)->getJson(route('billing.price-list', $theirs->id))->assertNotFound();
    }

    public function test_offline_bills_at_the_rate_the_counter_had_are_kept(): void
    {
        $list = $this->list('Wholesale', '10');
        $customer = $this->shopCustomer(['price_list_id' => $list->id]);
        $catalogueAt = now()->subHours(3)->toIso8601String();
        $number = fn (int $n) => 'SK1A/'.FiscalYear::code(now()).'/'.str_pad((string) $n, 4, '0', STR_PAD_LEFT);
        $bill = fn (int $n, string $rate) => [
            'id' => (string) Str::uuid7(), 'number' => $number($n), 'sold_at' => now()->subHours(2)->toIso8601String(),
            'mode' => 'quick', 'customer_id' => $customer->id, 'catalogue_at' => $catalogueAt,
            'items' => [['product_id' => $this->rice->id, 'qty' => 1, 'rate' => $rate]],
            'payments' => [['payment_method_id' => $this->methodId('cash'), 'amount' => $rate]],
        ];
        $sync = fn (array $bills) => $this->actingAs($this->cashier)->withCredentials()->withCookie(EnsureDeviceKey::COOKIE, $this->deviceKey)
            ->postJson(route('billing.sync'), ['sales' => $bills]);

        // Its rate now: fine. The normal price (the counter may not have known of the list): kept and flagged.
        // A rate nobody ever had: held for a manager.
        $sync([$bill(1, '45'), $bill(2, '50'), $bill(3, '30')])->assertOk()
            ->assertJsonPath('results.0.status', 'synced')
            ->assertJsonPath('results.0.issues', [])
            ->assertJsonPath('results.1.status', 'synced')
            ->assertJsonPath('results.1.issues.0.code', 'price_changed')
            ->assertJsonPath('results.2.status', 'held');

        // The rice price was ₹60 until an hour ago: 10% below it (₹54) was the list rate on the counter.
        $this->asSystem(fn () => DB::table('price_changes')->insert([
            'id' => (string) Str::uuid7(), 'account_id' => $this->shop->account_id, 'product_id' => $this->rice->id,
            'field' => 'selling_price', 'old_value' => '60', 'new_value' => '50', 'source' => 'form', 'created_at' => now()->subHour(),
        ]));
        $sync([$bill(4, '54')])->assertJsonPath('results.0.status', 'synced')->assertJsonPath('results.0.issues.0.code', 'price_changed');

        // The list's rule changed while the counter was offline: the old rate can't be rebuilt, so a manager decides.
        $this->asSystem(fn () => $list->forceFill(['discount_pct' => '20'])->save());
        $sync([$bill(5, '45')])->assertJsonPath('results.0.status', 'held');
        $sync([$bill(6, '40')])->assertJsonPath('results.0.status', 'synced'); // flagged only for the number gap left by bill 5
        $this->assertSame('Wholesale', $this->lastSale()->price_list_name);
    }

    public function test_managing_lists_and_rates(): void
    {
        $this->actingAs($this->cashier)->get(route('price-lists.index'))->assertForbidden();

        $this->actingAs($this->manager)->post(route('price-lists.store'), ['name' => 'Wholesale', 'discount_pct' => '5'])->assertSessionHasNoErrors();
        $list = $this->asSystem(fn () => PriceList::query()->where('account_id', $this->shop->account_id)->firstOrFail());
        $this->assertSame('5.00', (string) $list->discount_pct);
        $this->actingAs($this->manager)->post(route('price-lists.store'), ['name' => 'Wholesale'])->assertSessionHasErrors('name');
        $this->actingAs($this->manager)->post(route('price-lists.store'), ['name' => 'Silly', 'discount_pct' => '95'])->assertSessionHasErrors('discount_pct');

        // A fixed rate, one above the MRP (refused), then removing a rate.
        $this->actingAs($this->manager)->put(route('price-lists.items', $list), ['items' => [
            ['product_id' => $this->rice->id, 'price' => '44'],
            ['product_id' => $this->oil->id, 'price' => '211'],
        ]])->assertSessionHasErrors('items.1.price');
        $this->assertSame(0, $this->asSystem(fn () => PriceListItem::query()->count()), 'Nothing is saved when a rate is refused.');

        $this->actingAs($this->manager)->put(route('price-lists.items', $list), ['items' => [
            ['product_id' => $this->rice->id, 'price' => '44'],
            ['product_id' => $this->oil->id, 'price' => '190'],
        ]])->assertSessionHasNoErrors();
        $this->actingAs($this->manager)->put(route('price-lists.items', $list), ['items' => [
            ['product_id' => $this->oil->id, 'price' => null],
        ]])->assertSessionHasNoErrors();
        $this->assertSame(['44.00'], $this->asSystem(fn () => PriceListItem::query()->pluck('price')->map(fn ($p) => (string) $p)->all()));

        $this->actingAs($this->manager)->get(route('price-lists.show', $list))->assertInertia(fn (AssertableInertia $page) => $page
            ->component('price-lists/Show')
            ->where('list.name', 'Wholesale')
            ->has('rows.data', 2)
            ->where('rows.data.0.name', 'Oil')
            ->where('rows.data.0.rule_price', '189.05')
            ->where('rows.data.0.fixed_price', null)
            ->where('rows.data.1.fixed_price', '44.00'));
        $this->actingAs($this->manager)->get(route('price-lists.show', [$list, 'fixed' => 1]))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('rows.data', 1));
        $this->actingAs($this->manager)->get(route('price-lists.index'))->assertInertia(fn (AssertableInertia $page) => $page
            ->component('price-lists/Index')
            ->where('lists.0.items', 1)
            ->where('lists.0.customers', 0));

        // A customer is put on the list from their form; a list in use can't be deleted, only switched off.
        $customer = $this->shopCustomer();
        $this->actingAs($this->manager)->put(route('masters.update', ['customers', $customer->id]), [
            'name' => 'Meena Stores', 'price_list_id' => $list->id, 'is_active' => true,
        ])->assertSessionHasNoErrors();
        $this->assertSame($list->id, $this->asSystem(fn () => $customer->fresh()?->price_list_id));
        $this->actingAs($this->manager)->get(route('masters.index', 'customers'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('rows.data.0.price_list_name', 'Wholesale'));

        $this->actingAs($this->manager)->delete(route('price-lists.destroy', $list))->assertSessionHasErrors('delete');
        $this->actingAs($this->manager)->put(route('price-lists.update', $list), ['name' => 'Wholesale', 'discount_pct' => '5', 'is_active' => false])->assertSessionHasNoErrors();
        $this->assertFalse($this->asSystem(fn () => $list->fresh()?->is_active));

        $this->actingAs($this->manager)->put(route('masters.update', ['customers', $customer->id]), [
            'name' => 'Meena Stores', 'price_list_id' => '', 'is_active' => true,
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->manager)->delete(route('price-lists.destroy', $list))->assertRedirect(route('price-lists.index'));
        $this->assertSame(0, $this->asSystem(fn () => PriceList::query()->count() + PriceListItem::query()->count()));
    }

    public function test_another_accounts_lists_and_rates_stay_out_of_reach(): void
    {
        $mine = $this->list('Wholesale', '10', [$this->rice->id => '40']);
        $other = $this->storeWithLicence();
        $theirProduct = Product::factory()->create(['account_id' => $other->account_id]);
        $theirs = $this->asSystem(function () use ($other, $theirProduct) {
            $list = PriceList::query()->create(['account_id' => $other->account_id, 'name' => 'Theirs', 'discount_pct' => '50']);
            PriceListItem::query()->create(['account_id' => $other->account_id, 'price_list_id' => $list->id, 'product_id' => $theirProduct->id, 'price' => '1']);

            return $list;
        });

        $this->inShop($this->shop, function () use ($mine) {
            // Row-level security hides the other account's rows from raw queries too.
            $this->assertSame([$mine->id], DB::table('price_lists')->pluck('id')->all());
            $this->assertSame(1, DB::table('price_list_items')->count());
        });

        // Writing a row for another account is refused by the database.
        $this->expectException(QueryException::class);
        $this->inShop($this->shop, fn () => DB::table('price_lists')->insert([
            'id' => (string) Str::uuid7(), 'account_id' => $other->account_id, 'name' => 'Sneaky', 'discount_pct' => 0,
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]));
        unset($theirs);
    }

    public function test_a_customer_cannot_be_put_on_another_accounts_list_and_its_pages_are_not_found(): void
    {
        $other = $this->storeWithLicence();
        $theirs = $this->asSystem(fn () => PriceList::query()->create(['account_id' => $other->account_id, 'name' => 'Theirs', 'discount_pct' => '50']));
        $customer = $this->shopCustomer();

        $this->actingAs($this->manager)->put(route('masters.update', ['customers', $customer->id]), [
            'name' => 'Meena Stores', 'price_list_id' => $theirs->id, 'is_active' => true,
        ])->assertSessionHasErrors('price_list_id');
        $this->actingAs($this->manager)->get(route('price-lists.show', $theirs->id))->assertNotFound();
        $this->actingAs($this->manager)->put(route('price-lists.items', $theirs->id), ['items' => [['product_id' => $this->rice->id, 'price' => '1']]])->assertNotFound();

        // Suppliers have no price list.
        $this->actingAs($this->manager)->post(route('masters.store', 'suppliers'), ['name' => 'Agro', 'price_list_id' => $theirs->id, 'is_active' => true])
            ->assertSessionHasErrors('price_list_id');
    }
}
