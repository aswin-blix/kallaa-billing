<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDeviceKey;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Sale;
use App\Models\Unit;
use App\Models\User;
use App\Support\Stock\StockLedger;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsShop;
use Tests\Concerns\BuildsStores;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/** Phase 12F: products with sizes (one group, each size a product of its own). */
class ProductSizesTest extends TestCase
{
    use BuildsShop, BuildsStores, RefreshDatabase;

    private string $deviceKey = '0190f3a2-0000-7000-8000-00000000c12f';

    private User $manager;

    private User $cashier;

    private string $pcs;

    private string $masala;

    private string $sakthi;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-03 10:00:00');
        $this->makeShop();
        $this->counter($this->shop, key: $this->deviceKey, code: 'A');
        $this->manager = $this->shopUser();
        $this->cashier = $this->shopUser(User::ROLE_CASHIER);
        [$this->pcs, $this->masala, $this->sakthi] = $this->asSystem(fn () => [
            (string) Unit::query()->where('account_id', $this->shop->account_id)->where('short_name', 'pcs')->value('id'),
            Category::query()->create(['account_id' => $this->shop->account_id, 'name' => 'Masala'])->id,
            Brand::query()->create(['account_id' => $this->shop->account_id, 'name' => 'Sakthi'])->id,
        ]);
    }

    /** @return array<string, mixed> */
    private function sizeRow(string $value, string $price, array $extra = []): array
    {
        return [
            'option1_value' => $value, 'unit_id' => $this->pcs, 'selling_price' => $price, 'mrp' => $price,
            'purchase_price' => '10', 'gst_rate' => '5', 'hsn' => '09042211', 'is_active' => 1, ...$extra,
        ];
    }

    /** @param list<array<string, mixed>> $sizes */
    private function makeGroup(array $sizes, array $extra = []): ProductGroup
    {
        $this->actingAs($this->manager)->post(route('product-groups.store'), [
            'name' => 'SAKTHI CHILLI POWDER', 'name_ta' => 'சக்தி மிளகாய் தூள்', 'category_id' => $this->masala, 'brand_id' => $this->sakthi,
            'option1_name' => 'Size', 'price_includes_tax' => 1, 'track_stock' => 1, 'is_highlighted' => 1,
            'sizes' => $sizes, ...$extra,
        ])->assertSessionHasNoErrors()->assertRedirect();

        $group = $this->asSystem(fn () => ProductGroup::query()->where('account_id', $this->shop->account_id)->latest('created_at')->firstOrFail());
        // Some stock of every size, so they can be billed.
        $this->inShop($this->shop, fn () => DB::transaction(function () use ($group) {
            foreach (Product::query()->where('group_id', $group->id)->get() as $size) {
                app(StockLedger::class)->move($size, ['type' => 'opening', 'qty' => '10', 'unit_cost' => '10']);
            }
        }));

        return $group;
    }

    /** @return array<string, Product> option1_value => product */
    private function sizesOf(ProductGroup $group): array
    {
        return $this->asSystem(fn () => Product::query()->where('group_id', $group->id)->get()->keyBy('option1_value')->all());
    }

    private function bill(string $productId, string $qty = '1'): Sale
    {
        $this->actingAs($this->cashier)->withCookie(EnsureDeviceKey::COOKIE, $this->deviceKey)->post(route('billing.store'), [
            'id' => (string) Str::uuid7(),
            'mode' => 'quick',
            'items' => [['product_id' => $productId, 'qty' => $qty]],
            'payments' => [['payment_method_id' => $this->methodId('cash'), 'amount' => 100000]],
        ])->assertSessionHasNoErrors();

        return $this->asSystem(fn () => Sale::query()->with('items')->latest('created_at')->latest('id')->firstOrFail());
    }

    public function test_a_product_with_sizes_is_typed_once_and_each_size_is_a_product(): void
    {
        $group = $this->makeGroup([
            $this->sizeRow('50 g', '22', ['barcode' => '8901000000050']),
            $this->sizeRow('100 g', '42'),
            $this->sizeRow('1 kg', '380', ['gst_rate' => '0', 'hsn' => '09042219']),
        ]);

        $sizes = $this->sizesOf($group);
        $this->assertCount(3, $sizes);
        $this->assertSame('SAKTHI CHILLI POWDER 100 g', $sizes['100 g']->name);
        $this->assertSame('சக்தி மிளகாய் தூள் 100 g', $sizes['100 g']->name_ta);
        foreach ($sizes as $size) {
            $this->assertSame($this->masala, $size->category_id);
            $this->assertSame($this->sakthi, $size->brand_id);
            $this->assertTrue($size->is_highlighted);
            $this->assertStringStartsWith('P-', $size->code, 'Each size gets its own code.');
        }
        // Each size keeps its own tax details.
        $this->assertSame('0.00', $sizes['1 kg']->gst_rate);
        $this->assertSame('09042219', $sizes['1 kg']->hsn);
        $this->assertSame('5.00', $sizes['50 g']->gst_rate);

        // Billing a size works like any product, at the size's own price and GST rate.
        $sale = $this->bill($sizes['100 g']->id, '2');
        $this->assertSame('84.00', (string) $sale->grand_total);
        $this->assertSame('SAKTHI CHILLI POWDER 100 g', $sale->items->first()?->name);
        $this->assertSame('5.00', (string) $sale->items->first()?->gst_rate);
    }

    public function test_the_database_keeps_the_shared_details_the_same_on_every_size(): void
    {
        $group = $this->makeGroup([$this->sizeRow('50 g', '22'), $this->sizeRow('100 g', '42')]);
        $sizes = $this->sizesOf($group);
        $sale = $this->bill($sizes['50 g']->id);

        $this->inShop($this->shop, function () use ($group, $sizes) {
            // A size can't be given another name or category, even by a raw query.
            DB::table('products')->where('id', $sizes['50 g']->id)->update(['name' => 'SOMETHING ELSE', 'category_id' => null]);
            $row = DB::table('products')->where('id', $sizes['50 g']->id)->first(['name', 'category_id']);
            $this->assertSame('SAKTHI CHILLI POWDER 50 g', $row?->name);
            $this->assertSame($this->masala, $row?->category_id);

            // A change on the group reaches every size at once.
            DB::table('product_groups')->where('id', $group->id)->update(['name' => 'SAKTHI MILAGAI THOOL', 'category_id' => null]);
            $this->assertSame(
                ['SAKTHI MILAGAI THOOL 100 g', 'SAKTHI MILAGAI THOOL 50 g'],
                DB::table('products')->where('group_id', $group->id)->orderBy('name')->pluck('name')->all(),
            );
            $this->assertSame(0, DB::table('products')->where('group_id', $group->id)->whereNotNull('category_id')->count());
        });

        // A bill already made keeps the name it printed.
        $this->assertSame('SAKTHI CHILLI POWDER 50 g', $this->asSystem(fn () => $sale->items()->first()?->name));
    }

    public function test_changing_the_group_and_its_sizes_from_the_page(): void
    {
        $group = $this->makeGroup([$this->sizeRow('50 g', '22'), $this->sizeRow('100 g', '42')]);
        $sizes = $this->sizesOf($group);

        $rows = [
            [...$this->sizeRow('50 g', '24'), 'id' => $sizes['50 g']->id, 'code' => $sizes['50 g']->code],
            [...$this->sizeRow('100 g', '42'), 'id' => $sizes['100 g']->id, 'code' => $sizes['100 g']->code, 'is_active' => 0],
            $this->sizeRow('200 g', '80'),
        ];
        $this->actingAs($this->manager)->post(route('product-groups.update', $group), [
            'name' => 'SAKTHI CHILLI POWDER', 'option1_name' => 'Size', 'category_id' => $this->masala,
            'price_includes_tax' => 1, 'track_stock' => 1, 'sizes' => $rows,
        ])->assertSessionHasNoErrors();

        $after = $this->sizesOf($group);
        $this->assertCount(3, $after);
        $this->assertSame('24.00', $after['50 g']->selling_price);
        $this->assertFalse($after['100 g']->is_active);
        $this->assertSame($sizes['50 g']->code, $after['50 g']->code, 'Codes stay as they were.');
        $this->assertSame(1, $this->asSystem(fn () => DB::table('price_changes')->where('product_id', $sizes['50 g']->id)->where('field', 'selling_price')->count()));

        // The page shows the group and every size.
        $this->actingAs($this->manager)->get(route('product-groups.edit', $group))->assertOk()
            ->assertInertia(fn ($page) => $page->component('products/Group')->has('sizes', 3)->where('group.name', 'SAKTHI CHILLI POWDER'));
    }

    public function test_sizes_that_clash_are_refused(): void
    {
        $this->stockedProduct(['code' => 'OIL', 'barcode' => '8901234567897']);
        $group = $this->makeGroup([$this->sizeRow('50 g', '22')]);

        $base = ['name' => 'SAKTHI TURMERIC', 'option1_name' => 'Size', 'price_includes_tax' => 1, 'track_stock' => 1];
        $this->actingAs($this->manager)->post(route('product-groups.store'), [...$base, 'sizes' => [
            $this->sizeRow('100 g', '40'), $this->sizeRow('100 G', '40'),
        ]])->assertSessionHasErrors('sizes.1.option1_value');
        $this->actingAs($this->manager)->post(route('product-groups.store'), [...$base, 'sizes' => [
            $this->sizeRow('100 g', '40', ['barcode' => '8901234567897']),
        ]])->assertSessionHasErrors('sizes.0.barcode');
        $this->actingAs($this->manager)->post(route('product-groups.store'), [...$base, 'sizes' => [
            $this->sizeRow('100 g', '40', ['mrp' => '30']),
        ]])->assertSessionHasErrors('sizes.0.mrp');
        $this->actingAs($this->manager)->post(route('product-groups.store'), [...$base, 'name' => 'Sakthi Chilli Powder', 'sizes' => [
            $this->sizeRow('100 g', '40'),
        ]])->assertSessionHasErrors('name');
        $this->actingAs($this->manager)->post(route('product-groups.store'), [...$base, 'sizes' => []])
            ->assertSessionHasErrors('sizes');

        // The database refuses the same size twice in a group too.
        $this->expectException(QueryException::class);
        $this->inShop($this->shop, fn () => Product::factory()->create([
            'account_id' => $this->shop->account_id, 'group_id' => $group->id, 'option1_value' => '50 G',
        ]));
    }

    public function test_an_existing_product_joins_and_leaves_a_group_keeping_its_stock_and_bills(): void
    {
        $old = $this->stockedProduct(['name' => 'CHILLI PWD 250G', 'code' => 'CH250', 'selling_price' => '95', 'gst_rate' => '5'], '12');
        $sale = $this->bill($old->id);
        $group = $this->makeGroup([$this->sizeRow('100 g', '42')]);

        // A size that is already taken can't be used again.
        $this->actingAs($this->manager)->post(route('product-groups.attach', $group), ['product_id' => $old->id, 'option1_value' => '100 G'])
            ->assertSessionHasErrors('option1_value');
        $this->actingAs($this->manager)->post(route('product-groups.attach', $group), ['product_id' => $old->id, 'option1_value' => '250 g'])
            ->assertSessionHasNoErrors();

        $joined = $this->asSystem(fn () => $old->fresh());
        $this->assertSame('SAKTHI CHILLI POWDER 250 g', $joined?->name);
        $this->assertSame($this->masala, $joined?->category_id);
        $this->assertSame('CH250', $joined?->code);
        $this->assertSame('11.000', $this->stockQty($old), 'Stock stays with the product.');
        $this->assertSame('CHILLI PWD 250G', $this->asSystem(fn () => $sale->items()->first()?->name));

        // On its own page the shared details can't be changed and it can't become a service.
        $this->actingAs($this->manager)->get(route('products.edit', $old))
            ->assertInertia(fn ($page) => $page->where('product.group.id', $group->id)->where('product.group.size', '250 g'));
        $this->actingAs($this->manager)->post(route('products.update', $old), [
            'name' => 'RENAMED', 'unit_id' => $this->pcs, 'selling_price' => '99', 'gst_rate' => '5', 'item_type' => 'goods',
            'track_stock' => 1, 'is_active' => 1,
        ])->assertSessionHasNoErrors();
        $this->assertSame(['SAKTHI CHILLI POWDER 250 g', '99.00'], $this->asSystem(fn () => [$old->fresh()?->name, $old->fresh()?->selling_price]));
        $this->actingAs($this->manager)->post(route('products.update', $old), [
            'name' => 'X', 'unit_id' => $this->pcs, 'selling_price' => '99', 'gst_rate' => '18', 'item_type' => 'service',
        ])->assertSessionHasErrors('item_type');

        // Taken out again: it carries on with its full name.
        $this->actingAs($this->manager)->post(route('products.leave-group', $old))->assertRedirect(route('product-groups.edit', $group));
        $left = $this->asSystem(fn () => $old->fresh());
        $this->assertNull($left?->group_id);
        $this->assertSame('SAKTHI CHILLI POWDER 250 g', $left?->name);
    }

    public function test_make_sizes_from_an_existing_product(): void
    {
        $old = $this->stockedProduct(['name' => 'DOLO 650', 'code' => 'DOLO650', 'gst_rate' => '12', 'hsn' => '30049099'], '30');

        $this->actingAs($this->manager)->get(route('product-groups.create', ['from' => $old->id]))
            ->assertInertia(fn ($page) => $page->component('products/Group')->where('from.id', $old->id)->where('from.gst_rate', '12'));

        $this->actingAs($this->manager)->post(route('product-groups.store'), [
            'name' => 'DOLO', 'option1_name' => 'Strength', 'price_includes_tax' => 1, 'track_stock' => 1,
            'sizes' => [$this->sizeRow('500 mg', '25', ['gst_rate' => '12', 'hsn' => '30049099'])],
            'from_product_id' => $old->id, 'from_option1_value' => '650 mg',
        ])->assertSessionHasNoErrors();

        $group = $this->asSystem(fn () => ProductGroup::query()->where('name', 'DOLO')->firstOrFail());
        $keys = array_keys($this->sizesOf($group));
        sort($keys);
        $this->assertSame(['500 mg', '650 mg'], $keys);
        $this->assertSame('DOLO 650 mg', $this->asSystem(fn () => $old->fresh()?->name));
        $this->assertSame('30.000', $this->stockQty($old));
    }

    public function test_the_billing_screen_knows_which_items_are_sizes_online_and_offline(): void
    {
        $group = $this->makeGroup([$this->sizeRow('50 g', '22'), $this->sizeRow('100 g', '42')]);
        $sizes = $this->sizesOf($group);

        $this->actingAs($this->cashier)->withCookie(EnsureDeviceKey::COOKIE, $this->deviceKey)
            ->getJson(route('billing.lookup', ['q' => 'chilli']))
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.group_id', $group->id)
            ->assertJsonPath('data.0.group_name', 'SAKTHI CHILLI POWDER')
            ->assertJsonPath('data.0.group_name_ta', 'சக்தி மிளகாய் தூள்');

        $catalogue = $this->actingAs($this->cashier)->withCredentials()->withCookie(EnsureDeviceKey::COOKIE, $this->deviceKey)
            ->getJson(route('billing.catalogue'))->assertOk()->json('products');
        $item = collect($catalogue)->firstWhere('id', $sizes['100 g']->id);
        $this->assertSame($group->id, $item['group_id']);
        $this->assertSame('SAKTHI CHILLI POWDER', $item['group_name']);
        $this->assertSame('100 g', $item['size']);
    }

    public function test_import_with_group_and_size_columns(): void
    {
        $csv = "\xEF\xBB\xBFgroup,size,name,category,brand,unit,selling_price,mrp,gst_rate,hsn\n"
            ."AACHI SAMBAR POWDER,50 g,,Masala,Aachi,pcs,20,22,5,09109100\n"
            ."AACHI SAMBAR POWDER,200 g,,Masala,Aachi,pcs,75,80,5,09109100\n"
            ."AACHI SAMBAR POWDER,50 G,,Masala,Aachi,pcs,20,22,5,09109100\n"
            .",500 g,LOOSE ROW,,,pcs,10,,0,\n";

        $response = $this->actingAs($this->manager)->post(route('products.import-preview'), [
            'file' => UploadedFile::fake()->createWithContent('products.csv', $csv),
        ])->assertSessionHasNoErrors();
        parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->actingAs($this->manager)->get(route('products.import', ['token' => $query['token']]))
            ->assertInertia(fn ($page) => $page->where('preview.summary.create', 2)->where('preview.summary.error', 2));

        $this->actingAs($this->manager)->post(route('products.import-commit', $query['token']))->assertRedirect();

        $group = $this->asSystem(fn () => ProductGroup::query()->with('category')->where('name', 'AACHI SAMBAR POWDER')->firstOrFail());
        $this->assertSame('Masala', $group->category?->name);
        $this->assertSame('Size', $group->option1_name);
        $names = $this->asSystem(fn () => Product::query()->where('group_id', $group->id)->orderBy('selling_price')->pluck('name')->all());
        $this->assertSame(['AACHI SAMBAR POWDER 50 g', 'AACHI SAMBAR POWDER 200 g'], $names);
    }

    public function test_item_sales_can_add_up_the_sizes(): void
    {
        $group = $this->makeGroup([$this->sizeRow('50 g', '22'), $this->sizeRow('100 g', '42')]);
        $sizes = $this->sizesOf($group);
        $other = $this->stockedProduct(['name' => 'RICE', 'selling_price' => '50', 'gst_rate' => '0']);
        $this->bill($sizes['50 g']->id, '2');
        $this->bill($sizes['100 g']->id, '1');
        $this->bill($other->id);

        $this->actingAs($this->manager)->get(route('reports.show', ['item-sales', 'sizes_together' => 1]))->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('rows', 2)
                ->where('rows.0.name', 'SAKTHI CHILLI POWDER')
                ->where('rows.0.qty', '3.000')
                ->where('rows.0.sales', '86.00'));
        $this->actingAs($this->manager)->get(route('reports.show', 'item-sales'))
            ->assertInertia(fn ($page) => $page->has('rows', 3));
    }

    public function test_only_an_empty_group_can_be_deleted(): void
    {
        $group = $this->makeGroup([$this->sizeRow('50 g', '22')]);
        $this->actingAs($this->manager)->delete(route('product-groups.destroy', $group))->assertSessionHasErrors('group');

        $size = array_values($this->sizesOf($group))[0];
        $this->actingAs($this->manager)->post(route('products.leave-group', $size));
        $this->actingAs($this->manager)->delete(route('product-groups.destroy', $group))->assertRedirect(route('products.index'));
        $this->assertSame(0, $this->asSystem(fn () => ProductGroup::query()->count()));
    }

    public function test_another_accounts_groups_stay_out_of_reach(): void
    {
        $mine = $this->makeGroup([$this->sizeRow('50 g', '22')]);
        $other = $this->storeWithLicence();
        $theirs = $this->asSystem(fn () => ProductGroup::query()->create(['account_id' => $other->account_id, 'name' => 'THEIRS', 'option1_name' => 'Size']));
        $theirProduct = Product::factory()->create(['account_id' => $other->account_id]);

        $this->inShop($this->shop, fn () => $this->assertSame([$mine->id], DB::table('product_groups')->pluck('id')->all()));

        $this->actingAs($this->manager)->get(route('product-groups.edit', $theirs->id))->assertNotFound();
        $this->actingAs($this->manager)->post(route('product-groups.attach', $mine), ['product_id' => $theirProduct->id, 'option1_value' => '1 kg'])
            ->assertSessionHasErrors('product_id');
        $this->actingAs($this->manager)->get(route('product-groups.create', ['from' => $theirProduct->id]))
            ->assertInertia(fn ($page) => $page->where('from', null));

        // A product can't be put into another account's group, even by a raw query.
        $this->expectException(QueryException::class);
        $this->inShop($this->shop, fn () => Product::factory()->create([
            'account_id' => $this->shop->account_id, 'group_id' => $theirs->id, 'option1_value' => '1 kg',
        ]));
    }
}
