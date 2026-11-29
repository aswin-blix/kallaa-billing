<?php

namespace Tests\Feature;

use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Stock\StockLedger;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsShop;
use Tests\Concerns\BuildsStores;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

class ReorderTest extends TestCase
{
    use BuildsShop, BuildsStores, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeShop();
    }

    private function supplier(string $name): Supplier
    {
        return $this->asSystem(fn () => Supplier::query()->create([
            'account_id' => $this->shop->account_id, 'code' => '', 'name' => $name, 'state_code' => '33', 'is_active' => true,
        ]));
    }

    public function test_low_products_are_suggested_with_the_last_supplier_and_price(): void
    {
        $manager = $this->shopUser();
        $balaji = $this->supplier('Balaji Traders');
        $rice = $this->stockedProduct(['name' => 'Rice', 'min_stock' => '10', 'gst_rate' => '5'], '0');
        $oil = $this->stockedProduct(['name' => 'Oil', 'min_stock' => '5'], '20', '150');
        $this->stockedProduct(['name' => 'Soap', 'min_stock' => '0'], '0');
        $this->stockedProduct(['name' => 'Dal', 'min_stock' => '5'], '9', '90');

        // Bought 10 rice at ₹105 including 5% GST, then sold 6 in the last 30 days.
        $this->actingAs($manager)->post(route('purchases.store'), [
            'supplier_id' => $balaji->id,
            'purchase_date' => now()->subDays(5)->toDateString(),
            'prices_include_tax' => true,
            'post_now' => true,
            'items' => [['product_id' => $rice->id, 'qty' => 10, 'rate' => 105, 'gst_rate' => '5']],
        ])->assertSessionHasNoErrors();
        $this->inShop($this->shop, fn () => DB::transaction(fn () => app(StockLedger::class)->move($rice, ['type' => 'sale', 'qty' => '-6'])));

        // This store wants more oil on the shelf than the catalogue minimum.
        $this->asSystem(fn () => DB::table('store_products')->insert([
            'account_id' => $this->shop->account_id, 'store_id' => $this->shop->id, 'product_id' => $oil->id, 'min_stock' => '30',
        ]));

        $this->actingAs($manager)->get(route('reorder.index', ['cover' => 30]))
            ->assertInertia(fn ($page) => $page->component('reorder/Index')
                ->has('rows', 2)
                ->where('rows.0.name', 'Rice')
                ->where('rows.0.stock', '4.000')
                ->where('rows.0.daily_sales', '0.200')
                ->where('rows.0.suggested', '16') // at least 2 × min 10, minus 4 on the shelf
                ->where('rows.0.supplier', 'Balaji Traders')
                ->where('rows.0.last_rate', '100.00')
                ->where('rows.1.name', 'Oil')
                ->where('rows.1.min_stock', '30.000')
                ->where('rows.1.supplier', null));
    }

    public function test_selected_lines_become_one_draft_per_supplier(): void
    {
        $manager = $this->shopUser();
        $balaji = $this->supplier('Balaji Traders');
        $murugan = $this->supplier('Murugan Agencies');
        $rice = $this->stockedProduct(['name' => 'Rice', 'purchase_price' => '45', 'gst_rate' => '5'], '0');
        $dal = $this->stockedProduct(['name' => 'Dal', 'purchase_price' => '90', 'gst_rate' => '5'], '0');
        $oil = $this->stockedProduct(['name' => 'Oil', 'purchase_price' => '150', 'gst_rate' => '5'], '0');

        $this->actingAs($manager)->post(route('reorder.drafts'), [
            'lines' => [
                ['product_id' => $rice->id, 'supplier_id' => $balaji->id, 'qty' => '20', 'rate' => '44'],
                ['product_id' => $dal->id, 'supplier_id' => $balaji->id, 'qty' => '10'],
                ['product_id' => $oil->id, 'supplier_id' => $murugan->id, 'qty' => '5'],
            ],
        ])->assertSessionHasNoErrors()->assertRedirect(route('purchases.index', ['status' => 'draft']));

        $drafts = $this->asSystem(fn () => Purchase::query()->with('items')->orderBy('grand_total')->get());
        $this->assertCount(2, $drafts);
        $this->assertTrue($drafts->every(fn (Purchase $p) => $p->isDraft()));
        $this->assertSame([1, 2], $drafts->map(fn (Purchase $p) => $p->items->count())->all());
        // Balaji: 20 × 44 + 10 × 90 = 1780 + 5% GST = 1869.
        $this->assertSame('1869.00', $drafts[1]->grand_total);
        $this->assertSame(0, $this->asSystem(fn () => DB::table('stock_movements')->count()), 'Drafts do not move stock.');

        $this->actingAs($manager)->post(route('reorder.drafts'), [
            'lines' => [['product_id' => $rice->id, 'qty' => '20']],
        ])->assertSessionHasErrors('lines.0.supplier_id');
    }

    public function test_cashiers_cannot_see_reorder(): void
    {
        $this->actingAs($this->shopUser(User::ROLE_CASHIER))->get(route('reorder.index'))->assertForbidden();
    }
}
