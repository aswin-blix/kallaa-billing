<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDeviceKey;
use App\Models\Account;
use App\Models\Customer;
use App\Models\Einvoice;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\SaleDocument;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use App\Support\Business\BusinessType;
use App\Support\Catalogue\AccountDefaults;
use App\Support\Einvoice\EinvoicePayload;
use App\Support\Numbering\FiscalYear;
use App\Support\Tenancy\TenantContext;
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
 * Phase 12G step 5 (d): the counter sells by the strip or by the tablet (decision #111). A strip of 15
 * tablets has an MRP of ₹50; a line typed in strips is kept in tablets with unit_factor 15, prints as
 * "2 strip", and the e-invoice sends every line in tablets.
 */
class PackQuantitiesTest extends TestCase
{
    use BuildsShop, BuildsStores, RefreshDatabase;

    private const GSTIN = '33AAPFU0939F1Z2';

    private string $deviceKey = '0190f3a2-0000-7000-8000-00000000a5d5';

    private User $manager;

    private User $cashier;

    private Product $medicine;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-05 10:00:00');
        config(['einvoice.provider' => 'practice']);
        $this->makeShop([
            'name' => 'A Pharmacy', 'gstin' => self::GSTIN, 'address' => '12 Car Street', 'city' => 'Chennai', 'pincode' => '600001',
            'gst_turnover_above_5cr' => true, 'einvoice_enabled' => true,
        ]);
        $this->counter($this->shop, key: $this->deviceKey, code: 'A');
        $this->manager = $this->shopUser();
        $this->cashier = $this->shopUser(User::ROLE_CASHIER);
        $this->asSystem(fn () => BusinessType::apply(Account::query()->findOrFail($this->shop->account_id), 'medical_wholesale', app(AccountDefaults::class)));
        $unit = fn (string $short) => (string) $this->asSystem(fn () => Unit::query()->where('account_id', $this->shop->account_id)->where('short_name', $short)->value('id'));

        $this->actingAs($this->manager)->post(route('products.store'), [
            'name' => 'AMOXYCILLIN 500', 'unit_id' => $unit('pcs'), 'secondary_unit_id' => $unit('strip'), 'secondary_unit_factor' => '15',
            'prices_per_pack' => 1, 'purchase_price' => '36', 'selling_price' => '50', 'mrp' => '50', 'gst_rate' => '12', 'hsn' => '30042019',
            'price_includes_tax' => 1, 'track_stock' => 1, 'is_active' => 1,
        ])->assertSessionHasNoErrors();
        $this->medicine = $this->asSystem(fn () => Product::query()->where('name', 'AMOXYCILLIN 500')->firstOrFail());

        $supplier = $this->asSystem(fn () => Supplier::query()->create(['account_id' => $this->shop->account_id, 'code' => '', 'name' => 'Sri Pharma', 'state_code' => '33', 'is_active' => true]));
        $this->actingAs($this->manager)->post(route('purchases.store'), [
            'supplier_id' => $supplier->id, 'purchase_date' => now()->toDateString(), 'prices_include_tax' => false, 'post_now' => true,
            'items' => [['product_id' => $this->medicine->id, 'qty' => '10', 'unit' => 'pack', 'rate' => '36', 'gst_rate' => '12']],
        ])->assertSessionHasNoErrors();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, mixed>  $extra
     */
    private function bill(array $items, array $extra = []): TestResponse
    {
        return $this->actingAs($this->cashier)->withCookie(EnsureDeviceKey::COOKIE, $this->deviceKey)->post(route('billing.store'), [
            'id' => (string) Str::uuid7(),
            'mode' => 'quick',
            'items' => array_map(fn (array $i) => ['product_id' => $this->medicine->id, ...$i], $items),
            'payments' => [['payment_method_id' => $this->methodId('cash'), 'amount' => 100000]],
            ...$extra,
        ]);
    }

    private function lastSale(): Sale
    {
        return $this->asSystem(fn () => Sale::query()->with('items')->latest('created_at')->latest('id')->firstOrFail());
    }

    public function test_a_bill_can_be_typed_in_strips_and_in_tablets(): void
    {
        // 2 strips and 5 loose tablets.
        $this->bill([['qty' => '2', 'unit' => 'pack'], ['qty' => '5', 'unit' => 'base']])->assertSessionHasNoErrors();
        $sale = $this->lastSale();
        [$strips, $loose] = [$sale->items[0], $sale->items[1]];
        // Kept in tablets: 30 at ₹50 a strip = ₹100.00; 5 = ₹16.66, rounded down.
        $this->assertSame(['30.000', '15.0000', '15.0000', '100.00'], [$strips->qty, $strips->unit_factor, $strips->rate_per, $strips->line_total]);
        $this->assertSame(['5.000', '1.0000', '16.66'], [$loose->qty, $loose->unit_factor, $loose->line_total]);
        $this->assertSame('115.000', $this->stockQty($this->medicine));

        // Without a unit a line is in tablets, as before.
        $this->bill([['qty' => '3']])->assertSessionHasNoErrors();
        $this->assertSame(['3.000', '1.0000'], [$this->lastSale()->items[0]->qty, $this->lastSale()->items[0]->unit_factor]);
    }

    public function test_part_of_a_strip_must_come_to_whole_tablets(): void
    {
        $this->bill([['qty' => '1.5', 'unit' => 'pack']])
            ->assertSessionHasErrors(['items.0.qty' => '1.5 strip of AMOXYCILLIN 500 is 22.5 pcs; pcs are counted whole. Type it in pcs instead.']);
        $this->bill([['qty' => '7000', 'unit' => 'pack']])->assertSessionHasErrors('items.0.qty');
        $this->bill([['qty' => '2', 'unit' => 'box']])->assertSessionHasErrors('items.0.unit');
        $this->assertSame('150.000', $this->stockQty($this->medicine));
    }

    public function test_the_bill_prints_strips_and_the_rate_per_strip(): void
    {
        $this->bill([['qty' => '2', 'unit' => 'pack'], ['qty' => '2.4', 'unit' => 'pack'], ['qty' => '5', 'unit' => 'base']])->assertSessionHasNoErrors();
        $sale = $this->lastSale();

        foreach (['', 'a4'] as $paper) {
            $this->actingAs($this->manager)->get(route('sales.print', ['sale' => $sale, 'paper' => $paper]))
                ->assertOk()
                ->assertSeeInOrder(['2 strip', '2 strip + 6 pcs', '5'])
                ->assertSee('50.00');
        }
        $this->actingAs($this->manager)->get(route('sales.print', ['sale' => $sale, 'paper' => 'a4']))
            ->assertSee('50.00 / strip')->assertSee('5 pcs');
    }

    public function test_an_offline_bill_typed_in_strips_is_kept_in_tablets(): void
    {
        $this->actingAs($this->cashier)->withCredentials()->withCookie(EnsureDeviceKey::COOKIE, $this->deviceKey)->getJson(route('billing.catalogue'))
            ->assertOk()->assertJsonPath('products.0.pack_unit', 'strip')->assertJsonPath('products.0.pack_size', '15.0000');
        $this->actingAs($this->cashier)->withCookie(EnsureDeviceKey::COOKIE, $this->deviceKey)->getJson(route('billing.lookup', ['q' => 'AMOXY']))
            ->assertOk()->assertJsonPath('data.0.pack_unit', 'strip')->assertJsonPath('data.0.pack_size', '15.0000');

        $prefix = (string) $this->asSystem(fn () => Store::query()->findOrFail($this->shop->id)->bill_prefix);
        $this->actingAs($this->cashier)->withCredentials()->withCookie(EnsureDeviceKey::COOKIE, $this->deviceKey)
            ->postJson(route('billing.sync'), ['sales' => [[
                'id' => (string) Str::uuid7(),
                'number' => $prefix.'A/'.FiscalYear::code(now()).'/0001',
                'sold_at' => now()->subHour()->toIso8601String(),
                'mode' => 'quick',
                'items' => [['product_id' => $this->medicine->id, 'qty' => 1, 'unit' => 'pack', 'rate' => '50']],
                'payments' => [['payment_method_id' => $this->methodId('cash'), 'amount' => 50]],
                'grand_total' => '50.00',
            ]]])->assertOk()->assertJsonPath('results.0.status', 'synced');

        $line = $this->lastSale()->items[0];
        $this->assertSame(['15.000', '15.0000', '50.00'], [$line->qty, $line->unit_factor, $line->line_total]);
        $this->assertSame('135.000', $this->stockQty($this->medicine));
    }

    public function test_the_e_invoice_sends_every_line_in_tablets(): void
    {
        $clinic = $this->shopCustomer(['name' => 'City Clinic', 'gstin' => '33AAGCB7383J1ZF', 'state_code' => '33', 'address' => '4 Mount Road', 'city' => 'Chennai', 'pincode' => '600002']);
        $this->bill([['qty' => '2', 'unit' => 'pack'], ['qty' => '5', 'unit' => 'base']], ['customer_id' => $clinic->id])->assertSessionHasNoErrors();
        $sale = $this->lastSale();
        $einvoice = $this->asSystem(fn () => Einvoice::query()->withoutGlobalScopes()->where('sale_id', $sale->id)->firstOrFail());

        $payload = app(TenantContext::class)->runAs($this->shop->account_id, [$this->shop->id], $this->shop->id, function () use ($einvoice) {
            $sale = Sale::query()->with('items.product.unit')->findOrFail($einvoice->sale_id);

            return app(EinvoicePayload::class)->build($einvoice, $sale, Store::query()->findOrFail($sale->store_id), Customer::query()->find($sale->customer_id));
        });

        // Prices include 12% GST: ₹100 is ₹89.29 before tax, 30 tablets at ₹2.976; 5 loose tablets (₹16.66)
        // are ₹14.88 before tax, at ₹2.976 a tablet (the schema's 3 decimals).
        $items = $payload['ItemList'];
        $this->assertSame([30.0, 'PCS', 89.29, 2.976], [$items[0]['Qty'], $items[0]['Unit'], $items[0]['TotAmt'], $items[0]['UnitPrice']]);
        $this->assertSame([5.0, 'PCS', 14.88, 2.976], [$items[1]['Qty'], $items[1]['Unit'], $items[1]['TotAmt'], $items[1]['UnitPrice']]);
    }

    public function test_an_office_document_keeps_the_unit_it_was_typed_in(): void
    {
        $clinic = $this->shopCustomer(['name' => 'City Clinic']);
        $this->actingAs($this->manager)->post(route('documents.store'), [
            'kind' => 'quotation', 'customer_id' => $clinic->id, 'items' => [['product_id' => $this->medicine->id, 'qty' => 3, 'unit' => 'pack']],
        ])->assertSessionHasNoErrors();

        $line = $this->asSystem(fn () => SaleDocument::query()->with('items')->latest('created_at')->firstOrFail())->items[0];
        $this->assertSame(['45.000', '15.0000', '150.00'], [$line->qty, $line->unit_factor, $line->line_total]);
        $this->assertSame('150.000', $this->stockQty($this->medicine), 'A quotation moves no stock.');
        $this->assertSame(0, $this->asSystem(fn () => DB::table('sale_items')->count()));
    }

    public function test_documents_open_and_show_in_strips(): void
    {
        $clinic = $this->shopCustomer(['name' => 'City Clinic']);
        $this->actingAs($this->manager)->post(route('documents.store'), [
            'kind' => 'quotation', 'customer_id' => $clinic->id, 'items' => [['product_id' => $this->medicine->id, 'qty' => 3, 'unit' => 'pack']],
        ])->assertSessionHasNoErrors();
        $doc = $this->asSystem(fn () => SaleDocument::query()->latest('created_at')->firstOrFail());

        // Opened again (or made into an order or invoice) in strips.
        $this->actingAs($this->manager)->get(route('documents.edit', $doc))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('filled.items.0.qty', '3.000')->where('filled.items.0.unit', 'pack')
                ->where('filled.items.0.item.pack_unit', 'strip'));
        $this->actingAs($this->manager)->get(route('documents.show', $doc))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('document.items.0.qty_label', '3 strip')->where('document.items.0.rate_unit', 'strip'));
        $this->actingAs($this->manager)->get(route('documents.print', $doc))->assertOk()->assertSee('3 strip')->assertSee('50.00 / strip');
    }

    public function test_bill_and_purchase_pages_show_strips(): void
    {
        $this->bill([['qty' => '2', 'unit' => 'pack'], ['qty' => '5']])->assertSessionHasNoErrors();
        $this->actingAs($this->manager)->get(route('sales.show', $this->lastSale()))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('sale.items.0.qty_label', '2 strip')->where('sale.items.0.rate_unit', 'strip')
                ->where('sale.items.1.qty_label', '5 pcs'));

        $purchase = $this->asSystem(fn () => Purchase::query()->firstOrFail());
        $this->actingAs($this->manager)->get(route('purchases.show', $purchase))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('purchase.items.0.qty_label', '10 strip')->where('purchase.items.0.rate_unit', 'strip'));
        $this->actingAs($this->manager)->get(route('stock.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('rows.data.0.pack_label', '7 strip + 10 pcs'));
    }

    public function test_items_sold_or_bought_in_strips_can_come_back_in_strips(): void
    {
        $this->bill([['qty' => '2', 'unit' => 'pack']])->assertSessionHasNoErrors();
        $sale = $this->lastSale();
        $this->actingAs($this->manager)->get(route('sales.return', $sale))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('lines.0.pack_unit', 'strip')->where('lines.0.pack_size', '15.0000'));

        // 1 strip back: 15 tablets, half the line.
        $this->actingAs($this->manager)->post(route('sales.return.store', $sale->id), [
            'items' => [['sale_item_id' => $sale->items[0]->id, 'qty' => 1, 'unit' => 'pack', 'restock' => true]],
            'refund_method_id' => $this->methodId('cash'),
        ])->assertSessionHasNoErrors();
        $this->assertSame(['15.000', '50.00'], [
            (string) $this->asSystem(fn () => DB::table('sale_return_items')->value('qty')),
            (string) $this->asSystem(fn () => DB::table('sale_return_items')->value('line_total')),
        ]);
        $this->assertSame('135.000', $this->stockQty($this->medicine));

        // Only 1 strip is left.
        $this->actingAs($this->manager)->post(route('sales.return.store', $sale->id), [
            'items' => [['sale_item_id' => $sale->items[0]->id, 'qty' => 2, 'unit' => 'pack', 'restock' => true]],
        ])->assertSessionHasErrors(['items.0.qty' => 'Only 1 strip of AMOXYCILLIN 500 can still be returned.']);

        // A purchase in strips goes back in strips too.
        $purchase = $this->asSystem(fn () => Purchase::query()->with('items')->firstOrFail());
        $this->actingAs($this->manager)->post(route('purchases.return.store', $purchase->id), [
            'items' => [['purchase_item_id' => $purchase->items[0]->id, 'qty' => 2, 'unit' => 'pack']],
        ])->assertSessionHasNoErrors();
        $this->assertSame('30.000', (string) $this->asSystem(fn () => DB::table('purchase_return_items')->value('qty')));
        $this->assertSame('105.000', $this->stockQty($this->medicine));
    }
}
