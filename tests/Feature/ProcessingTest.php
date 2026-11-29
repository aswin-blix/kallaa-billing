<?php

namespace Tests\Feature;

use App\Models\Processing;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsShop;
use Tests\Concerns\BuildsStores;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

class ProcessingTest extends TestCase
{
    use BuildsShop, BuildsStores, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeShop();
    }

    public function test_outputs_share_the_input_cost_by_sales_value(): void
    {
        $manager = $this->shopUser();
        $chicken = $this->stockedProduct(['name' => 'Whole chicken', 'selling_price' => '200'], '20', '150');
        $curryCut = $this->stockedProduct(['name' => 'Curry cut', 'selling_price' => '260'], '0');
        $liver = $this->stockedProduct(['name' => 'Liver', 'selling_price' => '130'], '0');

        $this->actingAs($manager)->post(route('processing.store'), [
            'processed_on' => now()->toDateString(),
            'inputs' => [['product_id' => $chicken->id, 'qty' => '10']],
            'outputs' => [
                ['product_id' => $curryCut->id, 'qty' => '7'],
                ['product_id' => $liver->id, 'qty' => '1'],
            ],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame('10.000', $this->stockQty($chicken));
        $this->assertSame('7.000', $this->stockQty($curryCut));
        $this->assertSame('1.000', $this->stockQty($liver));

        $processing = $this->asSystem(fn () => Processing::query()->with('items')->firstOrFail());
        $this->assertMatchesRegularExpression('#^SK10/\d{4}/Y0001$#', $processing->number);
        $this->assertSame('1500.00', $processing->input_value);
        $this->assertSame('80.00', $processing->yield_pct);

        // Sales value: curry cut 7 × 260 = 1820, liver 1 × 130 = 130 → 93.33% / 6.67% of ₹1500.
        $out = $processing->items->where('direction', 'out')->values();
        $this->assertSame(['1400.00', '100.00'], $out->pluck('value')->all());
        $this->assertSame(['200.0000', '100.0000'], $out->pluck('unit_cost')->all());
        $this->assertSame(['93.33', '6.67'], $out->pluck('cost_share_pct')->all());

        $avg = $this->asSystem(fn () => DB::table('product_stocks')->where('product_id', $curryCut->id)->value('avg_cost'));
        $this->assertSame('200.0000', $avg);

        $this->actingAs($manager)->get(route('processing.show', $processing))
            ->assertInertia(fn ($page) => $page->component('processing/Show')->has('processing.items', 3));
        $this->actingAs($manager)->get(route('processing.index'))
            ->assertInertia(fn ($page) => $page->component('processing/Index')->has('processings.data', 1)->where('summary.value', '1500.00'));
    }

    public function test_cost_is_shared_by_quantity_when_outputs_have_no_price(): void
    {
        $bag = $this->stockedProduct(['name' => 'Rice bag', 'selling_price' => '0'], '2', '1000');
        $pack = $this->stockedProduct(['name' => 'Rice 1 kg', 'selling_price' => '0'], '0');
        $small = $this->stockedProduct(['name' => 'Rice ½ kg', 'selling_price' => '0'], '0');

        $this->actingAs($this->shopUser())->post(route('processing.store'), [
            'processed_on' => now()->toDateString(),
            'inputs' => [['product_id' => $bag->id, 'qty' => '1']],
            'outputs' => [['product_id' => $pack->id, 'qty' => '20'], ['product_id' => $small->id, 'qty' => '10']],
        ])->assertSessionHasNoErrors();

        $out = $this->asSystem(fn () => Processing::query()->firstOrFail()->items()->where('direction', 'out')->get());
        $this->assertSame(['666.67', '333.33'], $out->pluck('value')->all());
    }

    public function test_it_refuses_bad_entries(): void
    {
        $manager = $this->shopUser();
        $chicken = $this->stockedProduct(['name' => 'Whole chicken'], '5', '150');
        $cut = $this->stockedProduct(['name' => 'Curry cut'], '0');

        // More than in stock: nothing is saved.
        $this->actingAs($manager)->post(route('processing.store'), [
            'processed_on' => now()->toDateString(),
            'inputs' => [['product_id' => $chicken->id, 'qty' => '6']],
            'outputs' => [['product_id' => $cut->id, 'qty' => '4']],
        ])->assertSessionHasErrors('inputs.0.qty');
        $this->assertSame('5.000', $this->stockQty($chicken));
        $this->assertSame(0, $this->asSystem(fn () => Processing::query()->count()));

        // Same item on both sides.
        $this->actingAs($manager)->post(route('processing.store'), [
            'processed_on' => now()->toDateString(),
            'inputs' => [['product_id' => $chicken->id, 'qty' => '1']],
            'outputs' => [['product_id' => $chicken->id, 'qty' => '1']],
        ])->assertSessionHasErrors('outputs.0.product_id');

        $this->actingAs($manager)->post(route('processing.store'), [
            'processed_on' => now()->toDateString(),
            'inputs' => [['product_id' => $chicken->id, 'qty' => '1']],
        ])->assertSessionHasErrors('outputs');
    }

    public function test_cashiers_cannot_and_other_stores_cannot_see(): void
    {
        $this->actingAs($this->shopUser(User::ROLE_CASHIER))->get(route('processing.index'))->assertForbidden();

        $chicken = $this->stockedProduct(['name' => 'Whole chicken'], '5', '150');
        $cut = $this->stockedProduct(['name' => 'Curry cut'], '0');
        $this->actingAs($this->shopUser())->post(route('processing.store'), [
            'processed_on' => now()->toDateString(),
            'inputs' => [['product_id' => $chicken->id, 'qty' => '1']],
            'outputs' => [['product_id' => $cut->id, 'qty' => '1']],
        ])->assertSessionHasNoErrors();
        $processing = $this->asSystem(fn () => Processing::query()->firstOrFail());

        $other = $this->storeWithLicence(['account_id' => $this->shop->account_id]);
        $this->actingAs($this->shopUser(User::ROLE_MANAGER, $other))->get(route('processing.show', $processing))->assertNotFound();
        $this->inShop($other, function (): void {
            $this->assertSame(0, DB::table('processings')->count());
            $this->assertSame(0, DB::table('processing_items')->count());
        });
    }
}
