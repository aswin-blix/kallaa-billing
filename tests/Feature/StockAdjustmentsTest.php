<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\StockAdjustment;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsShop;
use Tests\Concerns\BuildsStores;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

class StockAdjustmentsTest extends TestCase
{
    use BuildsShop, BuildsStores, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeShop();
    }

    public function test_a_count_sets_stock_to_what_was_counted(): void
    {
        $manager = $this->shopUser();
        $rice = $this->stockedProduct(['name' => 'Rice'], '20', '40');
        $dal = $this->stockedProduct(['name' => 'Dal'], '5', '100');
        $salt = $this->stockedProduct(['name' => 'Salt', 'purchase_price' => '12'], '0');

        $this->actingAs($manager)->post(route('stock.adjustments.store'), [
            'kind' => 'count',
            'adjusted_on' => now()->toDateString(),
            'lines' => [
                ['product_id' => $rice->id, 'counted_qty' => '18'],
                ['product_id' => $dal->id, 'counted_qty' => '5'],
                ['product_id' => $salt->id, 'counted_qty' => '3'],
            ],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame('18.000', $this->stockQty($rice));
        $this->assertSame('5.000', $this->stockQty($dal));
        $this->assertSame('3.000', $this->stockQty($salt));

        $adjustment = $this->asSystem(fn () => StockAdjustment::query()->with('items')->firstOrFail());
        $this->assertMatchesRegularExpression('#^SK10/\d{4}/A0001$#', $adjustment->number);
        $this->assertSame(3, $adjustment->item_count);
        // −2 × 40 + 0 + 3 × 12 (purchase price, since salt had no average cost yet)
        $this->assertSame('-44.00', $adjustment->value);
        $this->assertSame(['20.000', '5.000', '0.000'], $adjustment->items->pluck('qty_before')->all());
        $this->assertSame(['-2.000', '0.000', '3.000'], $adjustment->items->pluck('qty')->all());

        $movements = $this->asSystem(fn () => StockMovement::query()->where('type', 'adjustment')->count());
        $this->assertSame(2, $movements, 'A line that matches the shelf moves nothing.');

        $this->actingAs($manager)->get(route('stock.adjustments.show', $adjustment))
            ->assertInertia(fn ($page) => $page->component('stock/adjustments/Show')->has('adjustment.items', 3));
        $this->actingAs($manager)->get(route('stock.adjustments.index'))
            ->assertInertia(fn ($page) => $page->component('stock/adjustments/Index')->has('adjustments.data', 1)->where('total', '-44.00'));
    }

    public function test_a_quantity_finer_than_a_gram_is_a_form_error_on_every_stock_screen(): void
    {
        // 0.0004 used to round to 0.000 inside the stock ledger and fail with a server error.
        $manager = $this->shopUser();
        $milk = $this->stockedProduct(['name' => 'Milk'], '10', '25');
        $curd = $this->stockedProduct(['name' => 'Curd'], '0');
        $today = now()->toDateString();

        $this->actingAs($manager)->post(route('stock.adjustments.store'), [
            'kind' => 'wastage', 'adjusted_on' => $today, 'lines' => [['product_id' => $milk->id, 'qty' => '0.0004', 'reason' => 'spoiled']],
        ])->assertSessionHasErrors('lines.0.qty');
        $this->actingAs($manager)->post(route('stock.adjustments.store'), [
            'kind' => 'count', 'adjusted_on' => $today, 'lines' => [['product_id' => $milk->id, 'counted_qty' => '9.0004']],
        ])->assertSessionHasErrors('lines.0.counted_qty');
        $this->actingAs($manager)->post(route('processing.store'), [
            'processed_on' => $today, 'inputs' => [['product_id' => $milk->id, 'qty' => '0.0004']], 'outputs' => [['product_id' => $curd->id, 'qty' => '1']],
        ])->assertSessionHasErrors('inputs.0.qty');
        $this->actingAs($manager)->post(route('purchases.store'), [
            'supplier_id' => $this->asSystem(fn () => Supplier::query()->value('id')), 'purchase_date' => $today, 'action' => 'post',
            'items' => [['product_id' => $milk->id, 'qty' => '0.0004', 'rate' => '10', 'gst_rate' => '0']],
        ])->assertSessionHasErrors('items.0.qty');

        $this->assertSame('10.000', $this->stockQty($milk));
    }

    public function test_wastage_removes_stock_with_a_reason(): void
    {
        $manager = $this->shopUser();
        $milk = $this->stockedProduct(['name' => 'Milk'], '10', '25');

        $this->actingAs($manager)->post(route('stock.adjustments.store'), [
            'kind' => 'wastage',
            'adjusted_on' => now()->toDateString(),
            'lines' => [['product_id' => $milk->id, 'qty' => '2', 'reason' => 'spoiled']],
        ])->assertSessionHasNoErrors();

        $this->assertSame('8.000', $this->stockQty($milk));
        $movement = $this->asSystem(fn () => StockMovement::query()->where('type', 'wastage')->firstOrFail());
        $this->assertSame('-50.00', $movement->value);

        $this->actingAs($manager)->get(route('stock.adjustments.index', ['kind' => 'wastage']))
            ->assertInertia(fn ($page) => $page->where('kind', 'wastage')->where('byReason.0.reason', 'spoiled')->where('total', '-50.00'));

        // More than is in stock is refused, and nothing is saved.
        $this->actingAs($manager)->post(route('stock.adjustments.store'), [
            'kind' => 'wastage',
            'adjusted_on' => now()->toDateString(),
            'lines' => [['product_id' => $milk->id, 'qty' => '9', 'reason' => 'expired']],
        ])->assertSessionHasErrors('lines.0.qty');
        $this->assertSame('8.000', $this->stockQty($milk));
        $this->assertSame(1, $this->asSystem(fn () => StockAdjustment::query()->count()));
    }

    public function test_wastage_needs_a_reason_and_a_quantity(): void
    {
        $milk = $this->stockedProduct(['name' => 'Milk'], '10', '25');

        $this->actingAs($this->shopUser())->post(route('stock.adjustments.store'), [
            'kind' => 'wastage',
            'adjusted_on' => now()->toDateString(),
            'lines' => [['product_id' => $milk->id, 'qty' => '0']],
        ])->assertSessionHasErrors(['lines.0.qty', 'lines.0.reason']);
    }

    public function test_a_category_can_be_loaded_for_counting(): void
    {
        $grains = $this->asSystem(fn () => Category::query()->create(['account_id' => $this->shop->account_id, 'name' => 'Grains']));
        $product = $this->stockedProduct(['name' => 'Rice', 'category_id' => $grains->id], '20', '40');
        $this->stockedProduct(['name' => 'Soap'], '4', '30');

        $this->actingAs($this->shopUser())->get(route('stock.adjustments.create', ['kind' => 'count', 'category' => $grains->id]))
            ->assertInertia(fn ($page) => $page->component('stock/adjustments/Form')->where('preload.0.id', $product->id)->where('preload.0.stock', '20.000')->has('preload', 1));
    }

    public function test_cashiers_cannot_and_other_stores_cannot_see(): void
    {
        $this->actingAs($this->shopUser(User::ROLE_CASHIER))->get(route('stock.adjustments.index'))->assertForbidden();

        $milk = $this->stockedProduct(['name' => 'Milk'], '10', '25');
        $this->actingAs($this->shopUser())->post(route('stock.adjustments.store'), [
            'kind' => 'wastage',
            'adjusted_on' => now()->toDateString(),
            'lines' => [['product_id' => $milk->id, 'qty' => '1', 'reason' => 'damaged']],
        ])->assertSessionHasNoErrors();
        $adjustment = $this->asSystem(fn () => StockAdjustment::query()->firstOrFail());

        $other = $this->storeWithLicence(['account_id' => $this->shop->account_id]);
        $otherManager = $this->shopUser(User::ROLE_MANAGER, $other);
        $this->actingAs($otherManager)->get(route('stock.adjustments.show', $adjustment))->assertNotFound();
        $this->actingAs($otherManager)->get(route('stock.adjustments.index', ['kind' => 'wastage']))
            ->assertInertia(fn ($page) => $page->has('adjustments.data', 0));

        // Row-level security hides the rows even from raw queries in the other store.
        $this->inShop($other, function (): void {
            $this->assertSame(0, DB::table('stock_adjustments')->count());
            $this->assertSame(0, DB::table('stock_adjustment_items')->count());
        });
    }
}
