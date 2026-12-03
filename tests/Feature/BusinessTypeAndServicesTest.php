<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDeviceKey;
use App\Models\Account;
use App\Models\Customer;
use App\Models\Einvoice;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockMovement;
use App\Models\Store;
use App\Models\Unit;
use App\Models\User;
use App\Support\Business\BusinessType;
use App\Support\Einvoice\EinvoicePayload;
use App\Support\Gst\GstPeriod;
use App\Support\Gst\Gstr1Builder;
use App\Support\Gst\Gstr1Json;
use App\Support\Gst\GstScope;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\BuildsShop;
use Tests\Concerns\BuildsStores;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/** Phase 12A: "What kind of business is this?" and items that are services, not goods. */
class BusinessTypeAndServicesTest extends TestCase
{
    use BuildsShop, BuildsStores, RefreshDatabase;

    private const GSTIN = '33AAPFU0939F1Z2';

    private string $deviceKey = '0190f3a2-0000-7000-8000-00000000c121';

    private User $owner;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-10 10:00:00');
        config(['einvoice.provider' => 'practice']);
        $this->makeShop(['gstin' => self::GSTIN, 'address' => '12 Car Street', 'city' => 'Chennai', 'pincode' => '600001']);
        $this->counter($this->shop, key: $this->deviceKey, code: 'A');
        $this->owner = $this->shopUser(User::ROLE_OWNER);
        $this->manager = $this->shopUser();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function account(): Account
    {
        return $this->asSystem(fn () => Account::query()->findOrFail($this->shop->account_id));
    }

    /** @return list<string> */
    private function unitCodes(): array
    {
        return $this->asSystem(fn () => Unit::query()->where('account_id', $this->shop->account_id)->where('is_active', true)->orderBy('code')->pluck('code')->all());
    }

    private function unitId(string $code): string
    {
        return (string) $this->asSystem(fn () => Unit::query()->where('account_id', $this->shop->account_id)->where('code', $code)->value('id'));
    }

    /** @param array<string, mixed> $attributes */
    private function service(array $attributes = []): Product
    {
        return Product::factory()->create([
            'account_id' => $this->shop->account_id, 'item_type' => Product::SERVICE, 'track_stock' => false,
            'name' => 'Haircut', 'selling_price' => '118', 'gst_rate' => '18', 'hsn' => '999721', ...$attributes,
        ]);
    }

    /** @param list<array{0: Product, 1: int|string}> $items */
    private function sell(array $items, ?Customer $customer = null): Sale
    {
        $id = (string) Str::uuid7();
        $this->actingAs($this->manager)->withCookie(EnsureDeviceKey::COOKIE, $this->deviceKey)->post(route('billing.store'), [
            'id' => $id,
            'mode' => 'quick',
            'customer_id' => $customer?->id,
            'items' => array_map(fn ($i) => ['product_id' => $i[0]->id, 'qty' => $i[1]], $items),
            'payments' => [['payment_method_id' => $this->methodId('cash'), 'amount' => 100000]],
        ])->assertSessionHasNoErrors();

        return $this->asSystem(fn () => Sale::query()->withoutGlobalScopes()->with('items')->findOrFail($id));
    }

    public function test_an_unanswered_account_works_as_a_grocery_shop_and_the_owner_is_asked_once(): void
    {
        $this->assertNull($this->account()->business_type);
        $this->assertSame(['type' => 'grocery', 'chosen' => false, 'features' => ['stock', 'scale', 'processing'], 'itemType' => 'goods'], BusinessType::present($this->account()));

        $this->actingAs($this->owner)->get(route('dashboard'))->assertInertia(fn (AssertableInertia $page) => $page
            ->has('businessTypeOptions', count(BusinessType::TYPES))
            ->where('tenant.business.chosen', false));
        // Only the owner answers for the business.
        $this->actingAs($this->manager)->get(route('dashboard'))->assertInertia(fn (AssertableInertia $page) => $page->where('businessTypeOptions', null));
        $this->actingAs($this->manager)->put(route('business-type.update'), ['business_type' => 'services'])->assertForbidden();

        $this->actingAs($this->owner)->put(route('business-type.update'), ['business_type' => 'services'])->assertSessionHasNoErrors();
        $this->assertSame('services', $this->account()->business_type);
        $this->actingAs($this->owner)->get(route('dashboard'))->assertInertia(fn (AssertableInertia $page) => $page
            ->where('businessTypeOptions', null)
            ->where('tenant.business.type', 'services')
            ->where('tenant.business.features', ['documents'])
            ->where('tenant.business.itemType', 'service'));
    }

    public function test_choosing_a_type_adds_its_units_and_changing_it_takes_nothing_away(): void
    {
        $before = $this->unitCodes();
        $this->actingAs($this->owner)->put(route('business-type.update'), ['business_type' => 'services'])->assertSessionHasNoErrors();
        $this->assertSame([...$before, 'HRS', 'JOB', 'NOS', 'SESSION', 'VISIT'], array_values(array_unique([...$before, ...array_diff($this->unitCodes(), $before)])));
        $this->assertEqualsCanonicalizing([...$before, 'HRS', 'JOB', 'NOS', 'SESSION', 'VISIT'], $this->unitCodes());

        // A unit the shop made itself with the same code is left alone.
        $this->asSystem(fn () => Unit::query()->create(['account_id' => $this->shop->account_id, 'name' => 'Strips', 'short_name' => 'str', 'code' => 'STRIP', 'decimals' => 0]));
        $this->actingAs($this->owner)->put(route('business-type.update'), ['business_type' => 'medical'])->assertSessionHasNoErrors();
        $codes = $this->unitCodes();
        $this->assertContains('HRS', $codes, 'Changing the type never removes units.');
        $this->assertContains('BTL', $codes);
        $this->assertSame(1, $this->asSystem(fn () => Unit::query()->where('account_id', $this->shop->account_id)->where('code', 'STRIP')->count()));

        $this->actingAs($this->owner)->put(route('business-type.update'), ['business_type' => 'shipyard'])->assertSessionHasErrors('business_type');
    }

    public function test_a_service_item_keeps_no_stock_and_carries_a_sac_code(): void
    {
        $this->actingAs($this->manager)->post(route('products.store'), [
            'item_type' => 'service',
            'name' => 'AC service',
            'unit_id' => $this->unitId('PCS'),
            'selling_price' => 590,
            'mrp' => 600, 'barcode' => '8901234567890', 'scale_code' => '0042', 'track_stock' => true, 'min_stock' => 5,
            'gst_rate' => '18',
            'hsn' => '998714',
        ])->assertSessionHasNoErrors();

        $service = $this->asSystem(fn () => Product::query()->where('account_id', $this->shop->account_id)->where('name', 'AC service')->firstOrFail());
        $this->assertSame('service', $service->item_type);
        $this->assertFalse($service->track_stock);
        $this->assertSame([null, null, null, '0.000', '0.00'], [$service->mrp, $service->barcode, $service->scale_code, $service->min_stock, $service->purchase_price]);

        // A service code starts with 99; goods codes never do.
        $this->actingAs($this->manager)->post(route('products.store'), ['item_type' => 'service', 'name' => 'Wrong', 'unit_id' => $this->unitId('PCS'), 'selling_price' => 10, 'gst_rate' => '18', 'hsn' => '1006'])
            ->assertSessionHasErrors('hsn');
        $this->actingAs($this->manager)->post(route('products.store'), ['name' => 'Rice', 'unit_id' => $this->unitId('KG'), 'purchase_price' => 40, 'selling_price' => 50, 'gst_rate' => '5', 'hsn' => '998714'])
            ->assertSessionHasErrors('hsn');

        // The database itself refuses a service that keeps stock.
        $this->expectException(QueryException::class);
        $this->asSystem(fn () => DB::table('products')->where('id', $service->id)->update(['track_stock' => true]));
    }

    public function test_an_item_with_stock_cannot_become_a_service(): void
    {
        $goods = $this->stockedProduct(['name' => 'Fan', 'hsn' => '8414'], '3');
        $this->actingAs($this->manager)->post(route('products.update', $goods), [
            'item_type' => 'service', 'name' => 'Fan', 'unit_id' => $goods->unit_id, 'selling_price' => 100, 'gst_rate' => '18', 'hsn' => '998714',
        ])->assertSessionHasErrors('item_type');
        $this->assertSame('goods', $this->asSystem(fn () => $goods->fresh()?->item_type));
    }

    public function test_selling_a_service_moves_no_stock_and_marks_the_line(): void
    {
        $haircut = $this->service();
        $oil = $this->stockedProduct(['name' => 'Oil', 'selling_price' => '118', 'gst_rate' => '18', 'hsn' => '151219'], '10', '80');

        $sale = $this->sell([[$haircut, 2], [$oil, 1]]);

        $this->assertSame([true, false], $sale->items->sortBy('line_no')->pluck('is_service')->all());
        $this->assertSame('354.00', $sale->grand_total);
        $this->assertSame(1, $this->asSystem(fn () => StockMovement::query()->where('source_id', $sale->id)->count()), 'Only the oil leaves stock.');
        $this->assertSame('9.000', $this->stockQty($oil));

        $this->actingAs($this->manager)->get(route('sales.print', $sale->id).'?print=0&paper=a4')->assertOk()->assertSee('Haircut');
    }

    public function test_gstr1_reports_services_with_unit_na_and_no_quantity(): void
    {
        $haircut = $this->service();
        $oil = $this->stockedProduct(['name' => 'Oil', 'selling_price' => '118', 'gst_rate' => '18', 'hsn' => '1512'], '10', '80');
        $this->sell([[$haircut, 3], [$oil, 2]]);

        [$g1, $json] = app(TenantContext::class)->runAs($this->shop->account_id, [$this->shop->id], $this->shop->id, function () {
            $scope = GstScope::current(app(TenantContext::class));
            $period = GstPeriod::for($scope->store, '2026-11');
            $g1 = app(Gstr1Builder::class)->build($scope, $period);

            return [$g1, app(Gstr1Json::class)->make($g1, $scope, $period)];
        });

        $rows = collect($g1['hsn_b2c'])->keyBy('hsn');
        $this->assertSame(['NA', '0.000', '300.00'], [$rows['999721']['uqc'], $rows['999721']['qty'], $rows['999721']['taxable']]);
        $this->assertSame(['PCS', '2.000'], [$rows['1512']['uqc'], $rows['1512']['qty']]);

        $line = collect($json['hsn']['hsn_b2c'])->firstWhere('hsn_sc', '999721');
        $this->assertSame(['NA', 0.0], [$line['uqc'], $line['qty']]);
    }

    public function test_e_invoice_marks_service_lines(): void
    {
        $this->asSystem(fn () => Store::query()->whereKey($this->shop->id)->update(['gst_turnover_above_5cr' => true, 'einvoice_enabled' => true]));
        $hotel = $this->shopCustomer(['name' => 'Hotel Saravana', 'gstin' => '33AAGCB7383J1ZF', 'state_code' => '33', 'address' => '4 Mount Road', 'city' => 'Chennai', 'pincode' => '600002']);
        $repair = $this->service(['name' => 'Fridge repair', 'hsn' => '998714']);
        $oil = $this->stockedProduct(['name' => 'Oil', 'selling_price' => '118', 'gst_rate' => '18', 'hsn' => '151219'], '10', '80');

        $sale = $this->sell([[$repair, 1], [$oil, 1]], $hotel);
        $einvoice = $this->asSystem(fn () => Einvoice::query()->withoutGlobalScopes()->where('sale_id', $sale->id)->firstOrFail());
        $this->assertSame(Einvoice::GENERATED, $einvoice->status, (string) $einvoice->error);

        $payload = app(TenantContext::class)->runAs($this->shop->account_id, [$this->shop->id], $this->shop->id, function () use ($einvoice) {
            $sale = Sale::query()->with('items.product.unit')->findOrFail($einvoice->sale_id);

            return app(EinvoicePayload::class)->build($einvoice, $sale, Store::query()->findOrFail($sale->store_id), Customer::query()->find($sale->customer_id));
        });
        $this->assertSame([['998714', 'Y'], ['151219', 'N']], array_map(fn ($i) => [$i['HsnCd'], $i['IsServc']], $payload['ItemList']));
    }

    public function test_import_reads_goods_and_services(): void
    {
        $this->actingAs($this->owner)->put(route('business-type.update'), ['business_type' => 'mixed'])->assertSessionHasNoErrors();
        $stocked = $this->stockedProduct(['code' => 'P-0500', 'name' => 'Fan'], '2');

        $csv = "code,type,name,unit,purchase_price,selling_price,mrp,gst_rate,hsn,track_stock\n"
            .",service,DOOR DELIVERY,NOS,0,30,40,18,996813,yes\n"
            .",,FRIDGE REPAIR,JOB,,500,,18,998714,\n"
            .",,PLAIN ITEM,PCS,5,10,,0,,\n"
            .",service,BAD SAC,NOS,0,10,,18,1006,\n"
            .",goods,BAD HSN,PCS,0,10,,18,998714,\n"
            .",lease,BAD TYPE,PCS,0,10,,18,,\n"
            ."P-0500,service,Fan,PCS,0,10,,18,998714,\n";

        $response = $this->actingAs($this->manager)->post(route('products.import-preview'), [
            'file' => UploadedFile::fake()->createWithContent('items.csv', $csv),
        ])->assertSessionHasNoErrors();
        parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->actingAs($this->manager)->get(route('products.import', ['token' => $query['token']]))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('preview.summary.create', 3)->where('preview.summary.error', 4));
        $this->actingAs($this->manager)->post(route('products.import-commit', $query['token']))->assertRedirect(route('products.index'));

        $this->asSystem(function () use ($stocked) {
            $items = Product::query()->where('account_id', $this->shop->account_id)->get()->keyBy('name');
            $this->assertSame(['service', false, null], [$items['DOOR DELIVERY']->item_type, $items['DOOR DELIVERY']->track_stock, $items['DOOR DELIVERY']->mrp]);
            $this->assertSame('service', $items['FRIDGE REPAIR']->item_type, 'A 99… code means a service.');
            $this->assertSame('goods', $items['PLAIN ITEM']->item_type, 'Goods and services: a row without a code is goods.');
            $this->assertSame('goods', $stocked->fresh()?->item_type, 'An item with stock is not turned into a service.');
        });
    }

    public function test_admin_can_set_the_kind_of_business(): void
    {
        $admin = User::factory()->create(['account_id' => null, 'role' => User::ROLE_OWNER, 'is_platform_admin' => true]);
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);

        $this->put(route('admin.accounts.update', $this->shop->account_id), ['name' => 'A Shop', 'business_type' => 'wholesale'])->assertSessionHasNoErrors();
        $this->assertSame('wholesale', $this->account()->business_type);
        $this->assertContains('BAG', $this->unitCodes());

        $this->put(route('admin.accounts.update', $this->shop->account_id), ['name' => 'A Shop', 'business_type' => 'circus'])->assertSessionHasErrors('business_type');
    }

    public function test_menus_hide_what_the_business_does_not_need(): void
    {
        $this->actingAs($this->owner)->put(route('business-type.update'), ['business_type' => 'services']);
        $this->actingAs($this->owner)->get(route('bill-settings.edit'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('tenant.business.features', ['documents']));
        // Hiding is only for the eyes: the pages still open (stock bought earlier can still be checked).
        $this->actingAs($this->owner)->get(route('stock.index'))->assertOk();
        $this->actingAs($this->owner)->get(route('business-type.edit'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('store/BusinessType')->where('current', 'services')->has('options', count(BusinessType::TYPES)));
    }
}
