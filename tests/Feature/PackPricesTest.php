<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDeviceKey;
use App\Models\Account;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleDocument;
use App\Models\StockBatch;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use App\Support\Business\BusinessType;
use App\Support\Catalogue\AccountDefaults;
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

/**
 * Phase 12G step 5 (b): prices kept with the pack they are for (decision #108). A strip of 15 tablets
 * has an MRP of ₹50; stock is counted in tablets; a loose tablet costs its share of the strip, rounded
 * down (DPCO 2013 para 29: never above the pro-rata price).
 */
class PackPricesTest extends TestCase
{
    use BuildsShop, BuildsStores, RefreshDatabase;

    private string $deviceKey = '0190f3a2-0000-7000-8000-00000000a5b5';

    private User $manager;

    private User $cashier;

    private string $pcs;

    private string $strip;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-05 10:00:00');
        $this->makeShop();
        $this->counter($this->shop, key: $this->deviceKey, code: 'A');
        $this->manager = $this->shopUser();
        $this->cashier = $this->shopUser(User::ROLE_CASHIER);
        $this->asSystem(fn () => BusinessType::apply(Account::query()->findOrFail($this->shop->account_id), 'medical_wholesale', app(AccountDefaults::class)));
        $unit = fn (string $short) => (string) $this->asSystem(fn () => Unit::query()->where('account_id', $this->shop->account_id)->where('short_name', $short)->value('id'));
        $this->pcs = $unit('pcs');
        $this->strip = $unit('strip');
        $this->supplier = $this->asSystem(fn () => Supplier::query()->create(['account_id' => $this->shop->account_id, 'code' => '', 'name' => 'Sri Pharma', 'state_code' => '33', 'is_active' => true]));
    }

    protected function tearDown(): void
    {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param array<string, mixed> $extra */
    private function form(array $extra = []): array
    {
        return [
            'name' => 'AMOXYCILLIN 500', 'unit_id' => $this->pcs, 'secondary_unit_id' => $this->strip, 'secondary_unit_factor' => '15',
            'prices_per_pack' => 1, 'purchase_price' => '36', 'selling_price' => '50', 'mrp' => '50', 'gst_rate' => '5', 'price_includes_tax' => 1,
            'track_stock' => 1, 'track_batches' => 1, 'is_active' => 1, ...$extra,
        ];
    }

    private function medicine(): Product
    {
        $this->actingAs($this->manager)->post(route('products.store'), $this->form())->assertSessionHasNoErrors();

        return $this->asSystem(fn () => Product::query()->where('account_id', $this->shop->account_id)->where('name', 'AMOXYCILLIN 500')->firstOrFail());
    }

    private function buy(Product $product, string $qty = '150', string $rate = '36'): TestResponse
    {
        return $this->actingAs($this->manager)->post(route('purchases.store'), [
            'supplier_id' => $this->supplier->id, 'purchase_date' => now()->toDateString(), 'prices_include_tax' => false, 'post_now' => true,
            'items' => [['product_id' => $product->id, 'qty' => $qty, 'rate' => $rate, 'gst_rate' => '5', 'batch_no' => 'AX1', 'expiry_date' => '2027-12-31', 'mrp' => '50']],
        ]);
    }

    /** @param list<array<string, mixed>> $items */
    private function bill(array $items, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->cashier)->withCookie(EnsureDeviceKey::COOKIE, $this->deviceKey)->post(route('billing.store'), [
            'id' => (string) Str::uuid7(),
            'mode' => 'quick',
            'items' => $items,
            'payments' => [['payment_method_id' => $this->methodId('cash'), 'amount' => 100000]],
        ]);
    }

    /** A statement the database must refuse, run in a savepoint so the test can go on. */
    private function assertRefused(\Closure $statement): void
    {
        try {
            $this->asSystem(fn () => DB::transaction($statement));
            $this->fail('The database allowed it.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }

    private function lastSale(): Sale
    {
        return $this->asSystem(fn () => Sale::query()->with('items')->latest('created_at')->latest('id')->firstOrFail());
    }

    public function test_prices_can_be_per_pack_only_when_there_is_a_pack(): void
    {
        $product = $this->medicine();
        $this->assertTrue($product->prices_per_pack);
        $this->assertSame(['15.0000', '50.00', '50.00'], [$product->price_per, $product->selling_price, $product->mrp]);

        // Without a pack the prices are per stock unit, whatever the form sent.
        $this->actingAs($this->manager)->post(route('products.store'), $this->form(['name' => 'LOOSE ONLY', 'secondary_unit_id' => '', 'secondary_unit_factor' => '']))->assertSessionHasNoErrors();
        $loose = $this->asSystem(fn () => Product::query()->where('name', 'LOOSE ONLY')->firstOrFail());
        $this->assertSame([false, '1.0000'], [$loose->prices_per_pack, $loose->price_per]);

        // The database agrees.
        $this->assertRefused(fn () => DB::table('products')->where('id', $loose->id)->update(['prices_per_pack' => true]));
    }

    public function test_a_purchase_keeps_the_rate_per_strip_and_the_cost_per_tablet(): void
    {
        $product = $this->medicine();
        $this->buy($product)->assertSessionHasNoErrors();

        $item = $this->asSystem(fn () => DB::table('purchase_items')->where('product_id', $product->id)->first());
        $this->assertNotNull($item);
        // 150 tablets at ₹36 a strip of 15 = ₹360.00; ₹2.40 a tablet.
        $this->assertSame(['36.0000', '15.0000', '360.00', '2.4000'], [$item->rate, $item->rate_per, $item->taxable_amount, $item->unit_cost]);
        $this->assertSame('150.000', $this->stockQty($product));

        // The batch MRP and the product's purchase price stay per strip.
        $batch = $this->asSystem(fn () => StockBatch::query()->where('product_id', $product->id)->firstOrFail());
        $this->assertSame('50.00', $batch->mrp);
        $this->assertSame('36.00', $this->asSystem(fn () => Product::query()->findOrFail($product->id))->purchase_price);
    }

    public function test_tablets_bill_at_their_share_of_the_strip_rounded_down(): void
    {
        $product = $this->medicine();
        $this->buy($product)->assertSessionHasNoErrors();

        // A whole strip, sold as 15 tablets: exactly the strip price.
        $this->bill([['product_id' => $product->id, 'qty' => 15]])->assertSessionHasNoErrors();
        $line = $this->lastSale()->items[0];
        $this->assertSame(['15.000', '50.00', '15.0000', '50.00', '50.00'], [$line->qty, $line->rate, $line->rate_per, $line->mrp, $line->line_total]);
        $this->assertSame('36.00', $this->lastSale()->cost_amount, '15 tablets at ₹2.40');

        // 5 loose tablets: ₹16.666… is billed as ₹16.66, never above the pro-rata price.
        $this->bill([['product_id' => $product->id, 'qty' => 5]])->assertSessionHasNoErrors();
        $this->assertSame('16.66', $this->lastSale()->items[0]->line_total);

        // The strip MRP still caps the strip rate.
        $this->bill([['product_id' => $product->id, 'qty' => 1, 'rate' => '51']], $this->manager)->assertSessionHasErrors('items.0.rate');
        $this->assertSame('130.000', $this->stockQty($product));
    }

    public function test_the_billing_screen_and_offline_catalogue_say_what_the_price_is_for(): void
    {
        $product = $this->medicine();
        $this->buy($product)->assertSessionHasNoErrors();

        $this->actingAs($this->cashier)->withCookie(EnsureDeviceKey::COOKIE, $this->deviceKey)
            ->getJson(route('billing.lookup', ['q' => 'AMOXY']))
            ->assertOk()->assertJsonPath('data.0.price_per', '15.0000')->assertJsonPath('data.0.price_unit', 'strip');

        $this->actingAs($this->manager)->getJson(route('products.lookup', ['q' => 'AMOXY']))
            ->assertOk()->assertJsonPath('data.0.price_per', '15.0000')->assertJsonPath('data.0.price_unit', 'strip');
    }

    public function test_office_documents_keep_the_rate_per_strip(): void
    {
        $product = $this->medicine();
        $customer = $this->asSystem(fn () => Customer::query()->create(['account_id' => $this->shop->account_id, 'code' => '', 'name' => 'City Clinic', 'is_active' => true]));
        $this->actingAs($this->manager)->post(route('documents.store'), [
            'kind' => 'quotation', 'customer_id' => $customer->id, 'items' => [['product_id' => $product->id, 'qty' => 20]],
        ])->assertSessionHasNoErrors();

        $doc = $this->asSystem(fn () => SaleDocument::query()->with('items')->latest('created_at')->firstOrFail());
        // 20 tablets = 1 strip and 5 loose: ₹50 + ₹16.66.
        $this->assertSame(['15.0000', '66.66'], [$doc->items[0]->rate_per, $doc->items[0]->line_total]);
    }

    public function test_unit_pack_size_and_price_basis_are_fixed_once_there_is_stock(): void
    {
        $product = $this->medicine();
        // Before any stock they can still change.
        $this->actingAs($this->manager)->post(route('products.update', $product), $this->form(['secondary_unit_factor' => '10']))->assertSessionHasNoErrors();
        $this->actingAs($this->manager)->post(route('products.update', $product), $this->form())->assertSessionHasNoErrors();

        $this->buy($product)->assertSessionHasNoErrors();
        $update = fn (array $extra) => $this->actingAs($this->manager)->post(route('products.update', $product), $this->form($extra));
        $update(['secondary_unit_factor' => '10'])->assertSessionHasErrors('secondary_unit_factor');
        $update(['prices_per_pack' => 0])->assertSessionHasErrors('prices_per_pack');
        $update(['unit_id' => $this->strip, 'secondary_unit_id' => ''])->assertSessionHasErrors('unit_id');
        // Anything else still saves.
        $update(['selling_price' => '48'])->assertSessionHasNoErrors();

        $this->actingAs($this->manager)->get(route('products.edit', $product))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('product.has_stock', true));

        // The database refuses it too.
        $this->assertRefused(fn () => DB::table('products')->where('id', $product->id)->update(['secondary_unit_factor' => 10]));
        $this->assertRefused(fn () => DB::table('products')->where('id', $product->id)->update(['unit_id' => $this->strip, 'secondary_unit_id' => null, 'prices_per_pack' => false]));
    }

    /** @param array<string, mixed> $line */
    private function buyTyped(Product $product, array $line, bool $post = true): TestResponse
    {
        return $this->actingAs($this->manager)->post(route('purchases.store'), [
            'supplier_id' => $this->supplier->id, 'purchase_date' => now()->toDateString(), 'prices_include_tax' => false, 'post_now' => $post,
            'items' => [['product_id' => $product->id, 'rate' => '36', 'gst_rate' => '5', 'batch_no' => 'AX1', 'expiry_date' => '2027-12-31', 'mrp' => '50', ...$line]],
        ]);
    }

    public function test_a_purchase_can_be_typed_in_strips(): void
    {
        $product = $this->medicine();
        // 10 strips and 1 free strip at ₹36 a strip.
        $this->buyTyped($product, ['qty' => '10', 'free_qty' => '1', 'unit' => 'pack'])->assertSessionHasNoErrors();

        $item = $this->asSystem(fn () => DB::table('purchase_items')->where('product_id', $product->id)->first());
        $this->assertNotNull($item);
        // Kept in tablets, like every other line: 150 + 15 tablets, ₹360.00, ₹2.1818 a tablet landed.
        $this->assertSame(['150.000', '15.000', '15.0000', '360.00', '2.1818'], [$item->qty, $item->free_qty, $item->unit_factor, $item->taxable_amount, $item->unit_cost]);
        $this->assertSame('165.000', $this->stockQty($product));

        // Typed in tablets: as before.
        $this->buyTyped($product, ['qty' => '20', 'unit' => 'base', 'batch_no' => 'AX2'])->assertSessionHasNoErrors();
        $this->assertSame('185.000', $this->stockQty($product));
    }

    public function test_part_of_a_strip_must_come_to_whole_tablets(): void
    {
        $product = $this->medicine();
        // 1.5 strips of 15 is 22.5 tablets: tablets are counted whole.
        $this->buyTyped($product, ['qty' => '1.5', 'unit' => 'pack'])
            ->assertSessionHasErrors(['items.0.qty' => '1.5 strip of AMOXYCILLIN 500 is 22.5 pcs; pcs are counted whole. Type it in pcs instead.']);
        $this->buyTyped($product, ['qty' => '10', 'free_qty' => '0.1', 'unit' => 'pack'])->assertSessionHasErrors('items.0.free_qty');
        $this->buyTyped($product, ['qty' => '9999999', 'unit' => 'pack'])->assertSessionHasErrors('items.0.qty');
        // 2.4 strips is 36 tablets: fine.
        $this->buyTyped($product, ['qty' => '2.4', 'unit' => 'pack'])->assertSessionHasNoErrors();
        $this->assertSame('36.000', $this->stockQty($product));

        // A product without a pack ignores the pack unit.
        $this->actingAs($this->manager)->post(route('products.store'), $this->form(['name' => 'LOOSE ONLY', 'secondary_unit_id' => '', 'secondary_unit_factor' => '']))->assertSessionHasNoErrors();
        $loose = $this->asSystem(fn () => Product::query()->where('name', 'LOOSE ONLY')->firstOrFail());
        $this->buyTyped($loose, ['qty' => '3', 'unit' => 'pack'])->assertSessionHasNoErrors();
        $this->assertSame('3.000', $this->stockQty($loose));
        $this->buyTyped($loose, ['qty' => '3', 'unit' => 'box'])->assertSessionHasErrors('items.0.unit');
    }

    public function test_a_draft_typed_in_strips_opens_in_strips(): void
    {
        $product = $this->medicine();
        $this->buyTyped($product, ['qty' => '10', 'free_qty' => '1', 'unit' => 'pack'], post: false)->assertSessionHasNoErrors();
        $id = (string) $this->asSystem(fn () => DB::table('purchases')->value('id'));

        $this->actingAs($this->manager)->get(route('purchases.edit', $id))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('purchase.items.0.qty', '10.000')->where('purchase.items.0.free_qty', '1.000')->where('purchase.items.0.unit', 'pack')
                ->where('purchase.items.0.product.pack_unit', 'strip')->where('purchase.items.0.product.pack_size', '15.0000'));

        // Saved again as it opened: still 150 + 15 tablets.
        $this->actingAs($this->manager)->put(route('purchases.update', $id), [
            'supplier_id' => $this->supplier->id, 'purchase_date' => now()->toDateString(), 'prices_include_tax' => false, 'post_now' => true,
            'items' => [['product_id' => $product->id, 'qty' => '10.000', 'free_qty' => '1.000', 'unit' => 'pack', 'rate' => '36', 'gst_rate' => '5', 'batch_no' => 'AX1', 'expiry_date' => '2027-12-31', 'mrp' => '50']],
        ])->assertSessionHasNoErrors();
        $this->assertSame('165.000', $this->stockQty($product));
    }

    public function test_stock_is_valued_per_tablet(): void
    {
        $product = $this->medicine();
        $this->buy($product)->assertSessionHasNoErrors();

        // 150 tablets: ₹360.00 at cost, ₹500.00 at ₹50 a strip.
        $this->actingAs($this->manager)->get(route('reports.show', ['report' => 'stock-valuation']))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('totals.cost_value', '360.00')->where('totals.sell_value', '500.00'));
    }
}
