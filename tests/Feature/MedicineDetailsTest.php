<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDeviceKey;
use App\Models\Account;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Unit;
use App\Models\User;
use App\Support\Business\BusinessType;
use App\Support\Catalogue\AccountDefaults;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\BuildsShop;
use Tests\Concerns\BuildsStores;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/** Phase 12G step 2: a product's schedule, maker, composition and narcotic mark. */
class MedicineDetailsTest extends TestCase
{
    use BuildsShop, BuildsStores, RefreshDatabase;

    private string $deviceKey = '0190f3a2-0000-7000-8000-00000000c1a2';

    private User $manager;

    private User $cashier;

    private string $pcs;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-05 10:00:00');
        $this->makeShop();
        $this->counter($this->shop, key: $this->deviceKey, code: 'A');
        $this->manager = $this->shopUser();
        $this->cashier = $this->shopUser(User::ROLE_CASHIER);
        $this->pcs = (string) $this->asSystem(fn () => Unit::query()->where('account_id', $this->shop->account_id)->where('short_name', 'pcs')->value('id'));
        $this->asSystem(fn () => BusinessType::apply(Account::query()->findOrFail($this->shop->account_id), 'medical', app(AccountDefaults::class)));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param array<string, mixed> $extra */
    private function form(array $extra = []): array
    {
        return ['name' => 'AMOXIL 500', 'unit_id' => $this->pcs, 'selling_price' => '78', 'mrp' => '82', 'gst_rate' => '5', 'track_stock' => 1, 'is_active' => 1, ...$extra];
    }

    private function product(string $name = 'AMOXIL 500'): Product
    {
        return $this->asSystem(fn () => Product::query()->where('account_id', $this->shop->account_id)->where('name', $name)->firstOrFail());
    }

    /** @return array<string, mixed> */
    private function sizeRow(string $value): array
    {
        return ['option1_value' => $value, 'unit_id' => $this->pcs, 'selling_price' => '30', 'mrp' => '32', 'purchase_price' => '20', 'gst_rate' => '5', 'hsn' => '30049099', 'is_active' => 1];
    }

    public function test_a_product_keeps_its_schedule_maker_composition_and_narcotic_mark(): void
    {
        $this->actingAs($this->manager)->post(route('products.store'), $this->form([
            'drug_schedule' => 'H', 'manufacturer' => ' Cipla Ltd ', 'composition' => 'Amoxycillin 500 mg', 'is_narcotic' => 0,
        ]))->assertSessionHasNoErrors();
        $product = $this->product();
        $this->assertSame(['H', 'Cipla Ltd', 'Amoxycillin 500 mg', false], [$product->drug_schedule, $product->manufacturer, $product->composition, $product->is_narcotic]);

        $this->actingAs($this->manager)->get(route('products.edit', $product))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('product.drug_schedule', 'H')->where('product.manufacturer', 'Cipla Ltd')->where('drugSchedules', ['H', 'H1', 'X', 'C']));

        // A form that doesn't send the medicine fields (a grocery shop's) leaves them as they are.
        $this->actingAs($this->manager)->post(route('products.update', $product), $this->form(['selling_price' => '80']))->assertSessionHasNoErrors();
        $this->assertSame('H', $this->product()->drug_schedule);
        $this->assertSame('Amoxycillin 500 mg', $this->product()->composition);

        // Sent empty: cleared.
        $this->actingAs($this->manager)->post(route('products.update', $product), $this->form([
            'drug_schedule' => null, 'manufacturer' => null, 'composition' => 'Amoxycillin 500 mg', 'is_narcotic' => 1,
        ]))->assertSessionHasNoErrors();
        $product = $this->product();
        $this->assertSame([null, null, 'Amoxycillin 500 mg', true], [$product->drug_schedule, $product->manufacturer, $product->composition, $product->is_narcotic]);

        $this->actingAs($this->manager)->post(route('products.update', $product), $this->form(['drug_schedule' => 'Z']))->assertSessionHasErrors('drug_schedule');
    }

    public function test_a_service_is_never_a_scheduled_medicine(): void
    {
        $this->actingAs($this->manager)->post(route('products.store'), $this->form([
            'name' => 'INJECTION CHARGE', 'item_type' => 'service', 'track_stock' => 0, 'mrp' => null, 'hsn' => '999312',
            'drug_schedule' => 'H', 'manufacturer' => 'Nobody', 'is_narcotic' => 1,
        ]))->assertSessionHasNoErrors();
        $service = $this->product('INJECTION CHARGE');
        $this->assertSame([null, null, false], [$service->drug_schedule, $service->manufacturer, $service->is_narcotic]);

        // The database refuses it too.
        $this->expectException(QueryException::class);
        $this->asSystem(fn () => DB::table('products')->where('id', $service->id)->update(['drug_schedule' => 'X']));
    }

    public function test_the_sizes_of_one_medicine_share_the_details_and_the_database_keeps_them_the_same(): void
    {
        $this->actingAs($this->manager)->post(route('product-groups.store'), [
            'name' => 'DOLO', 'option1_name' => 'Strength', 'price_includes_tax' => 1, 'track_stock' => 1,
            'drug_schedule' => 'H', 'manufacturer' => 'Micro Labs', 'composition' => 'Paracetamol', 'is_narcotic' => 0,
            'sizes' => [$this->sizeRow('500 mg'), $this->sizeRow('650 mg')],
        ])->assertSessionHasNoErrors();
        $group = $this->asSystem(fn () => ProductGroup::query()->where('name', 'DOLO')->firstOrFail());
        $this->assertSame(['H', 'Micro Labs', 'Paracetamol'], [$group->drug_schedule, $group->manufacturer, $group->composition]);

        $sizes = fn () => $this->asSystem(fn () => Product::query()->where('group_id', $group->id)->orderBy('option1_value')->get());
        foreach ($sizes() as $size) {
            $this->assertSame(['H', 'Micro Labs', 'Paracetamol', false], [$size->drug_schedule, $size->manufacturer, $size->composition, $size->is_narcotic]);
        }

        // Changed on the group: every size follows in the same step.
        $rows = $sizes()->map(fn (Product $p) => [...$this->sizeRow((string) $p->option1_value), 'id' => $p->id])->all();
        $this->actingAs($this->manager)->post(route('product-groups.update', $group), [
            'name' => 'DOLO', 'option1_name' => 'Strength', 'price_includes_tax' => 1, 'track_stock' => 1,
            'drug_schedule' => 'H1', 'manufacturer' => 'Micro Labs Ltd', 'composition' => 'Paracetamol', 'is_narcotic' => 1,
            'sizes' => $rows,
        ])->assertSessionHasNoErrors();
        foreach ($sizes() as $size) {
            $this->assertSame(['H1', 'Micro Labs Ltd', true], [$size->drug_schedule, $size->manufacturer, $size->is_narcotic]);
        }

        // A size can't differ: its own form and even a direct write are overruled by the group.
        $one = $sizes()->first();
        $this->actingAs($this->manager)->post(route('products.update', $one), $this->form(['name' => 'x', 'drug_schedule' => 'X', 'manufacturer' => 'Other']))->assertSessionHasNoErrors();
        $this->asSystem(fn () => DB::table('products')->where('id', $one->id)->update(['drug_schedule' => null, 'composition' => 'Something else']));
        $one = $this->asSystem(fn () => Product::query()->findOrFail($one->id));
        $this->assertSame(['H1', 'Micro Labs Ltd', 'Paracetamol'], [$one->drug_schedule, $one->manufacturer, $one->composition]);

        $this->actingAs($this->manager)->get(route('product-groups.edit', $group))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('group.drug_schedule', 'H1')->where('group.is_narcotic', true)->where('drugSchedules', ['H', 'H1', 'X', 'C']));
    }

    public function test_search_by_salt_finds_every_medicine_that_has_it_online_and_offline(): void
    {
        $this->stockedProduct(['name' => 'CALPOL 500', 'composition' => 'Paracetamol 500 mg', 'manufacturer' => 'GSK', 'selling_price' => '15', 'mrp' => '16']);
        $this->stockedProduct(['name' => 'DOLO 650', 'composition' => 'Paracetamol 650 mg', 'drug_schedule' => 'H', 'selling_price' => '30', 'mrp' => '32']);
        $this->stockedProduct(['name' => 'AMOXIL 500', 'composition' => 'Amoxycillin 500 mg', 'drug_schedule' => 'H', 'is_narcotic' => true, 'selling_price' => '78', 'mrp' => '82']);

        $found = $this->actingAs($this->cashier)->withCookie(EnsureDeviceKey::COOKIE, $this->deviceKey)
            ->getJson(route('billing.lookup', ['q' => 'paracetamol']))->assertOk()->json('data');
        $this->assertEqualsCanonicalizing(['CALPOL 500', 'DOLO 650'], array_column($found, 'name'));
        $dolo = collect($found)->firstWhere('name', 'DOLO 650');
        $this->assertSame(['H', 'Paracetamol 650 mg', false], [$dolo['drug_schedule'], $dolo['composition'], $dolo['is_narcotic']]);

        $catalogue = $this->actingAs($this->cashier)->withCredentials()->withCookie(EnsureDeviceKey::COOKIE, $this->deviceKey)
            ->getJson(route('billing.catalogue'))->assertOk()->json('products');
        $amoxil = collect($catalogue)->firstWhere('name', 'AMOXIL 500');
        $this->assertSame(['H', 'Amoxycillin 500 mg', true], [$amoxil['drug_schedule'], $amoxil['composition'], $amoxil['is_narcotic']]);

        // The product list: search by salt, filter by schedule or narcotic, badge data.
        $names = function (array $query): array {
            $out = [];
            $this->actingAs($this->manager)->get(route('products.index', $query))->assertInertia(function (AssertableInertia $page) use (&$out) {
                $out = array_column($page->toArray()['props']['products']['data'], 'name');

                return $page;
            });
            sort($out);

            return $out;
        };
        $this->assertSame(['CALPOL 500', 'DOLO 650'], $names(['search' => 'paracetamol']));
        $this->assertSame(['AMOXIL 500', 'DOLO 650'], $names(['schedule' => 'H']));
        $this->assertSame(['AMOXIL 500'], $names(['schedule' => 'narcotic']));
        $this->assertCount(3, $names(['schedule' => 'nonsense']), 'an unknown filter is ignored');
    }

    public function test_import_reads_the_medicine_columns(): void
    {
        $csv = "\xEF\xBB\xBFname,unit,selling_price,mrp,gst_rate,hsn,schedule,manufacturer,salt,narcotic,group,size\n"
            ."AMOXIL 500,pcs,78,82,5,30041030,Schedule H,Cipla Ltd,Amoxycillin 500 mg,no,,\n"
            ."ALPRAX 0.25,pcs,20,22,5,30049099,h1,Torrent,Alprazolam 0.25 mg,yes,,\n"
            ."CROCIN,pcs,15,16,5,30049099,,,Paracetamol 500 mg,,,\n"
            ."BAD ONE,pcs,15,16,5,30049099,Z,,,,,\n"
            .",pcs,30,32,5,30049099,H,Micro Labs,Paracetamol,,DOLO,650 mg\n";

        $response = $this->actingAs($this->manager)->post(route('products.import-preview'), [
            'file' => UploadedFile::fake()->createWithContent('products.csv', $csv),
        ])->assertSessionHasNoErrors();
        parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->actingAs($this->manager)->get(route('products.import', ['token' => $query['token']]))
            ->assertInertia(fn ($page) => $page->where('preview.summary.create', 4)->where('preview.summary.error', 1)->where('preview.unknownHeaders', []));
        $this->actingAs($this->manager)->post(route('products.import-commit', $query['token']))->assertRedirect();

        $amoxil = $this->product('AMOXIL 500');
        $this->assertSame(['H', 'Cipla Ltd', 'Amoxycillin 500 mg', false], [$amoxil->drug_schedule, $amoxil->manufacturer, $amoxil->composition, $amoxil->is_narcotic]);
        $alprax = $this->product('ALPRAX 0.25');
        $this->assertSame(['H1', true], [$alprax->drug_schedule, $alprax->is_narcotic]);
        $this->assertNull($this->product('CROCIN')->drug_schedule);
        // A new group made by the import takes the details, and so does its size.
        $dolo = $this->product('DOLO 650 mg');
        $this->assertSame(['H', 'Micro Labs', 'Paracetamol'], [$dolo->drug_schedule, $dolo->manufacturer, $dolo->composition]);

        // Empty cells on a later import leave what the product has.
        $again = "name,code,unit,selling_price,mrp,gst_rate\nAMOXIL 500,{$amoxil->code},pcs,80,82,5\n";
        $response = $this->actingAs($this->manager)->post(route('products.import-preview'), ['file' => UploadedFile::fake()->createWithContent('p.csv', $again)]);
        parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->actingAs($this->manager)->post(route('products.import-commit', $query['token']))->assertRedirect();
        $this->assertSame(['H', 'Cipla Ltd', '80.00'], [$this->product()->drug_schedule, $this->product()->manufacturer, (string) $this->product()->selling_price]);
    }

    public function test_the_import_template_has_medicine_columns_only_for_medicine_businesses(): void
    {
        $template = $this->actingAs($this->manager)->get(route('products.import-template'))->assertOk()->getContent();
        $this->assertStringContainsString('size,schedule,manufacturer,composition,narcotic', (string) $template);
        $this->assertStringContainsString('AMOXYCILLIN 500 CAP', (string) $template);

        $this->asSystem(fn () => BusinessType::apply(Account::query()->findOrFail($this->shop->account_id), 'grocery', app(AccountDefaults::class)));
        $template = $this->actingAs($this->manager)->get(route('products.import-template'))->assertOk()->getContent();
        $this->assertStringNotContainsString('schedule', (string) $template);
    }
}
