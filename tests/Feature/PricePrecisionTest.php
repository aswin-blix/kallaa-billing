<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDeviceKey;
use App\Models\PriceChange;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsShop;
use Tests\Concerns\BuildsStores;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * Phase 12G step 5 (a): prices are kept to 6 decimals per stock unit, so a strip price shared over its
 * tablets adds back up: ₹50 a strip of 15 is 3.333333 a tablet, and 15 tablets bill at ₹50.00, never
 * above the MRP on the strip.
 */
class PricePrecisionTest extends TestCase
{
    use BuildsShop, BuildsStores, RefreshDatabase;

    private string $deviceKey = '0190f3a2-0000-7000-8000-00000000a5a5';

    private User $manager;

    private User $cashier;

    private Product $tablet;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-05 10:00:00');
        $this->makeShop();
        $this->counter($this->shop, key: $this->deviceKey, code: 'A');
        $this->manager = $this->shopUser();
        $this->cashier = $this->shopUser(User::ROLE_CASHIER);
        // A ₹50 strip of 15, kept in tablets.
        $this->tablet = $this->asSystem(fn () => Product::factory()->create([
            'account_id' => $this->shop->account_id, 'name' => 'AMOXYCILLIN 500', 'selling_price' => '3.333333', 'mrp' => '3.333333',
            'purchase_price' => '2.4', 'gst_rate' => 12, 'track_batches' => true,
        ]));
    }

    protected function tearDown(): void
    {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        parent::tearDown();
    }

    /** @param list<array<string, mixed>> $items */
    private function bill(array $items): TestResponse
    {
        return $this->actingAs($this->cashier)->withCookie(EnsureDeviceKey::COOKIE, $this->deviceKey)->post(route('billing.store'), [
            'id' => (string) Str::uuid7(),
            'mode' => 'quick',
            'items' => $items,
            'payments' => [['payment_method_id' => $this->methodId('cash'), 'amount' => 100000]],
        ]);
    }

    private function buyStrips(): void
    {
        $supplier = $this->asSystem(fn () => Supplier::query()->create(['account_id' => $this->shop->account_id, 'code' => '', 'name' => 'Sri Pharma', 'state_code' => '33', 'is_active' => true]));
        $this->actingAs($this->manager)->post(route('purchases.store'), [
            'supplier_id' => $supplier->id, 'purchase_date' => now()->toDateString(), 'prices_include_tax' => false, 'post_now' => true,
            // 10 strips at ₹36 a strip: 150 tablets at 2.4.
            'items' => [['product_id' => $this->tablet->id, 'qty' => 150, 'rate' => '2.4', 'gst_rate' => '12', 'batch_no' => 'AX1', 'expiry_date' => '2027-12-31', 'mrp' => '3.333333']],
        ])->assertSessionHasNoErrors();
    }

    public function test_prices_keep_six_decimals_and_read_back_short(): void
    {
        $fresh = $this->asSystem(fn () => Product::query()->findOrFail($this->tablet->id));
        $this->assertSame(['3.333333', '3.333333', '2.40'], [$fresh->selling_price, $fresh->mrp, $fresh->purchase_price]);
        // Stored as numeric(16,6); the cast only drops the zeros a whole price doesn't need.
        $this->assertSame('2.400000', $this->asSystem(fn () => DB::table('products')->where('id', $this->tablet->id)->value('purchase_price')));
    }

    public function test_a_full_strip_sold_as_tablets_bills_at_the_strip_price_and_not_above_the_mrp(): void
    {
        $this->buyStrips();

        $this->bill([['product_id' => $this->tablet->id, 'qty' => 15]])->assertSessionHasNoErrors();
        $sale = $this->asSystem(fn () => Sale::query()->with('items')->latest('created_at')->firstOrFail());
        $this->assertSame('3.333333', $sale->items[0]->rate);
        $this->assertSame('3.333333', $sale->items[0]->mrp);
        $this->assertSame('50.00', $sale->items[0]->line_total);

        // One paisa-millionth above the batch MRP is above the MRP.
        $this->bill([['product_id' => $this->tablet->id, 'qty' => 1, 'rate' => '3.333334']])->assertSessionHasErrors('items.0.rate');
    }

    public function test_price_history_keeps_the_exact_price(): void
    {
        $this->actingAs($this->manager)->post(route('products.update', $this->tablet), [
            'name' => $this->tablet->name, 'unit_id' => $this->tablet->unit_id, 'gst_rate' => '12', 'track_stock' => 1, 'track_batches' => 1, 'is_active' => 1,
            'selling_price' => '3.166667', 'mrp' => '3.333333',
        ])->assertSessionHasNoErrors();

        $change = $this->asSystem(fn () => PriceChange::query()->where('product_id', $this->tablet->id)->where('field', 'selling_price')->firstOrFail());
        $this->assertSame(['3.333333', '3.166667'], [$change->old_value, $change->new_value]);
    }
}
