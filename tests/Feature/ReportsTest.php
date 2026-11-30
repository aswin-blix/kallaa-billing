<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDeviceKey;
use App\Models\Category;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Reports\ReportRegistry;
use App\Support\Stock\StockLedger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsShop;
use Tests\Concerns\BuildsStores;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;
use ZipArchive;

class ReportsTest extends TestCase
{
    use BuildsShop, BuildsStores, RefreshDatabase;

    private string $deviceKey = '0190f3a2-0000-7000-8000-00000000d333';

    private User $manager;

    private Product $rice;

    private Product $oil;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeShop(['name' => 'A Shop']);
        $this->counter($this->shop, key: $this->deviceKey, code: 'A');
        $this->manager = $this->shopUser();
        // Rice: ₹50 incl. 5% GST, cost ₹30. Oil: ₹118 incl. 18% GST, cost ₹80.
        $this->rice = $this->stockedProduct(['name' => 'Rice', 'selling_price' => '52.50', 'gst_rate' => '5', 'hsn' => '1006'], '100', '30');
        $this->oil = $this->stockedProduct(['name' => 'Oil', 'selling_price' => '118', 'gst_rate' => '18', 'hsn' => '1512'], '50', '80');
    }

    /** @param list<array{0: Product, 1: int}> $items */
    private function sell(array $items, array $payments, array $extra = []): TestResponse
    {
        return $this->actingAs($this->manager)->withCookie(EnsureDeviceKey::COOKIE, $this->deviceKey)->post(route('billing.store'), [
            'id' => (string) Str::uuid7(),
            'mode' => 'quick',
            'items' => array_map(fn ($i) => ['product_id' => $i[0]->id, 'qty' => $i[1]], $items),
            'payments' => array_map(fn ($p) => ['payment_method_id' => $this->methodId($p[0]), 'amount' => $p[1]], $payments),
            ...$extra,
        ]);
    }

    private function report(string $key, array $query = [], ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->manager)->get(route('reports.show', ['report' => $key, ...$query]));
    }

    private function reportTempFiles(): int
    {
        return count(glob(sys_get_temp_dir().DIRECTORY_SEPARATOR.'kallaa-report-*') ?: []);
    }

    public function test_every_report_opens_exports_and_prints_even_when_empty(): void
    {
        $this->actingAs($this->manager)->get(route('reports.index'))
            ->assertInertia(fn ($page) => $page->component('reports/Index')->has('reports', 13));

        foreach (array_keys(app(ReportRegistry::class)->all()) as $key) {
            $this->report($key)->assertOk()->assertInertia(fn ($page) => $page->component('reports/Show')->where('report.key', $key)->has('columns'));
            $before = $this->reportTempFiles();
            $excel = $this->actingAs($this->manager)->get(route('reports.excel', ['report' => $key]));
            $excel->assertOk();
            $this->assertStringContainsString('.xlsx', (string) $excel->headers->get('content-disposition'));
            ob_start();
            $excel->sendContent();
            ob_end_clean();
            $this->assertSame($before, $this->reportTempFiles(), 'the export leaves nothing behind once sent');
            $this->actingAs($this->manager)->get(route('reports.print', ['report' => $key]))->assertOk()->assertSee('Kallaa Billing');
        }

        $this->report('no-such-report')->assertNotFound();
        $this->actingAs($this->shopUser(User::ROLE_CASHIER))->get(route('reports.index'))->assertForbidden();
    }

    public function test_a_name_that_looks_like_a_formula_is_exported_as_plain_text(): void
    {
        $sneaky = $this->stockedProduct(['name' => '=HYPERLINK("http://evil.test","Rice")', 'selling_price' => '10', 'gst_rate' => '0'], '10', '5');
        $this->sell([[$sneaky, 1]], [['cash', 10]])->assertSessionHasNoErrors();

        $response = $this->actingAs($this->manager)->get(route('reports.excel', ['report' => 'item-sales']))->assertOk();
        $zip = new ZipArchive;
        $zip->open($response->baseResponse->getFile()->getPathname());
        $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();

        $this->assertStringContainsString('HYPERLINK', $sheet);
        $this->assertStringNotContainsString('<f>', $sheet, 'no cell may be a formula');
    }

    public function test_sales_reports_add_up(): void
    {
        $customer = $this->shopCustomer(['state_code' => '33', 'gstin' => '33AAAAA0000A1Z5']);
        $this->sell([[$this->rice, 2], [$this->oil, 1]], [['cash', 300]])->assertSessionHasNoErrors();       // 105 + 118 = 223 cash
        $this->sell([[$this->oil, 2]], [['upi', 236]])->assertSessionHasNoErrors();                          // 236 UPI
        $this->sell([[$this->rice, 4]], [['cash', 100]], ['customer_id' => $customer->id])->assertSessionHasNoErrors(); // 210, 110 credit, B2B
        $this->sell([[$this->rice, 1]], [['cash', 53]])->assertSessionHasNoErrors();                           // ₹53 after round-off, cancelled below
        $cancelled = $this->asSystem(fn () => Sale::query()->orderByDesc('number')->firstOrFail());
        $this->actingAs($this->manager)->post(route('sales.cancel', $cancelled))->assertSessionHasNoErrors();

        $this->report('sales-summary')->assertInertia(fn ($page) => $page
            ->has('rows', 1)
            ->where('totals.bills', '3')
            ->where('totals.net', '669.00')
            ->where('totals.cash', '323.00')
            ->where('totals.upi', '236.00')
            ->where('totals.credit', '110.00'));

        $this->report('sales-register')->assertInertia(fn ($page) => $page->has('rows', 3)->where('totals.due', '110.00'));

        // Rice: 6 sold, before GST 6 × 50 = 300, cost 180. Oil: 3 sold, 3 × 100 = 300, cost 240.
        $this->report('item-sales')->assertInertia(fn ($page) => $page
            ->where('rows.0.name', 'Oil') // ₹354 of sales, ahead of rice's ₹315
            ->where('rows.0.profit', '60.00')
            ->where('rows.1.name', 'Rice')
            ->where('rows.1.qty', '6.000')
            ->where('rows.1.taxable', '300.00')
            ->where('rows.1.cost', '180.00')
            ->where('rows.1.profit', '120.00')
            ->where('rows.1.margin', '40.0')
            ->where('totals.profit', '180.00'));

        $this->report('category-sales')->assertInertia(fn ($page) => $page->where('totals.sales', '669.00'));

        // GST: B2B 5% on 200; B2C 5% on 100, 18% on 300.
        $this->report('gst-sales')->assertInertia(fn ($page) => $page
            ->has('rows', 3)
            ->where('rows.0.type', 'B2B')
            ->where('rows.0.taxable', '200.00')
            ->where('rows.0.cgst', '5.00')
            ->where('rows.0.sgst', '5.00')
            ->where('totals.taxable', '600.00')
            ->where('totals.total', '669.00'));

        $this->report('hsn-summary')->assertInertia(fn ($page) => $page
            ->where('rows.0.hsn', '1006')
            ->where('rows.0.qty', '6.000')
            ->where('rows.1.hsn', '1512')
            ->where('rows.1.taxable', '300.00'));

        $this->report('collections')->assertInertia(fn ($page) => $page->where('totals.cash', '323.00')->where('totals.total', '559.00'));

        // Customer pays ₹40 later: collections show it as credit received; dues fall to ₹70.
        $this->actingAs($this->manager)->post(route('receipts.store'), [
            'customer_id' => $customer->id, 'payment_method_id' => $this->methodId('cash'), 'amount' => 40, 'received_on' => now()->toDateString(),
        ])->assertSessionHasNoErrors();
        $this->report('collections')->assertInertia(fn ($page) => $page->where('totals.credit_received', '40.00')->where('totals.total', '599.00'));
        $this->report('customer-dues')->assertInertia(fn ($page) => $page
            ->where('rows.0.customer', 'Meena Stores')
            ->where('rows.0.days_0_30', '70.00')
            ->where('totals.due', '70.00'));
    }

    public function test_profit_purchases_and_stock_reports(): void
    {
        $this->sell([[$this->rice, 10]], [['cash', 525]])->assertSessionHasNoErrors(); // before GST 500, cost 300
        $this->actingAs($this->manager)->post(route('expenses.store'), [
            'expense_category_id' => $this->expenseCategoryId(), 'payment_method_id' => $this->methodId('cash'), 'amount' => 50, 'spent_on' => now()->toDateString(),
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->manager)->post(route('stock.adjustments.store'), [
            'kind' => 'wastage', 'adjusted_on' => now()->toDateString(),
            'lines' => [['product_id' => $this->oil->id, 'qty' => '1', 'reason' => 'damaged']],                   // 80 lost
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->manager)->post(route('stock.adjustments.store'), [
            'kind' => 'count', 'adjusted_on' => now()->toDateString(),
            'lines' => [['product_id' => $this->rice->id, 'counted_qty' => '88']],                                  // 90 → 88: 60 short
        ])->assertSessionHasNoErrors();

        $this->report('profit')->assertInertia(fn ($page) => $page
            ->has('rows', 1)
            ->where('rows.0.sales', '500.00')
            ->where('rows.0.gross_profit', '200.00')
            ->where('rows.0.expenses', '50.00')
            ->where('rows.0.stock_loss', '140.00')
            ->where('rows.0.net_profit', '10.00'));

        $this->report('stock-loss')->assertInertia(fn ($page) => $page
            ->where('rows.0.name', 'Oil')
            ->where('rows.0.wastage', '80.00')
            ->where('rows.1.shortage', '60.00')
            ->where('totals.loss', '140.00'));

        // Rice 88 × 30 + oil 49 × 80 = 2640 + 3920.
        $this->report('stock-valuation')->assertInertia(fn ($page) => $page->where('totals.cost_value', '6560.00'));

        $supplier = $this->asSystem(fn () => Supplier::query()->create(['account_id' => $this->shop->account_id, 'code' => '', 'name' => 'Balaji', 'state_code' => '33', 'is_active' => true]));
        $this->actingAs($this->manager)->post(route('purchases.store'), [
            'supplier_id' => $supplier->id, 'purchase_date' => now()->toDateString(), 'prices_include_tax' => false, 'post_now' => true,
            'paid_now' => 100, 'payment_method_id' => $this->methodId('cash'),
            'items' => [['product_id' => $this->rice->id, 'qty' => 10, 'rate' => 30, 'gst_rate' => '5']],          // 300 + 15 GST
        ])->assertSessionHasNoErrors();

        $this->report('purchase-register')->assertInertia(fn ($page) => $page
            ->has('rows', 1)
            ->where('rows.0.supplier', 'Balaji')
            ->where('totals.taxable', '300.00')
            ->where('totals.total', '315.00')
            ->where('totals.due', '215.00'));
        $this->report('supplier-dues')->assertInertia(fn ($page) => $page->where('rows.0.supplier', 'Balaji')->where('totals.due', '215.00'));
    }

    public function test_owners_see_all_stores_together_or_split_and_managers_only_their_own(): void
    {
        $branch = $this->storeWithLicence(['account_id' => $this->shop->account_id, 'name' => 'B Shop', 'invoice_prefix' => 'BR']);
        $owner = $this->staffMember($this->shop, User::ROLE_OWNER);

        $this->sell([[$this->rice, 2]], [['cash', 105]])->assertSessionHasNoErrors();
        // A bill in the branch, written directly in its context.
        $this->inShop($branch, function () use ($branch): void {
            DB::transaction(function () use ($branch): void {
                Sale::query()->create([
                    'id' => (string) Str::uuid7(), 'store_id' => $branch->id, 'number' => 'BRA/2627/0001', 'status' => 'completed',
                    'sale_date' => now()->toDateString(), 'sold_at' => now(), 'counter_code' => 'A',
                    'taxable_amount' => '400.00', 'grand_total' => '400.00', 'paid_amount' => '400.00', 'cost_amount' => '300.00', 'is_tax_invoice' => false,
                ]);
                app(StockLedger::class)->move($this->oil, ['type' => 'opening', 'qty' => '40', 'unit_cost' => '80']);
            });
        });

        $this->report('sales-summary', ['store' => $this->shop->id], $owner)->assertInertia(fn ($page) => $page->where('totals.net', '105.00')->has('stores', 2));
        $this->report('sales-summary', ['store' => 'all'], $owner)->assertInertia(fn ($page) => $page->has('rows', 1)->where('totals.net', '505.00')->where('filters.store', 'all'));
        $this->report('sales-summary', ['store' => 'all', 'by_store' => 1], $owner)->assertInertia(fn ($page) => $page
            ->has('rows', 2)
            ->where('columns.1.key', 'store')
            ->where('totals.net', '505.00'));
        $this->report('sales-register', ['store' => 'all'], $owner)->assertInertia(fn ($page) => $page->has('rows', 2)->where('columns.1.key', 'store'));
        $this->report('profit', ['store' => 'all', 'by_store' => 1], $owner)->assertInertia(fn ($page) => $page->has('rows', 2)->where('totals.gross_profit', '140.00'));
        $this->report('stock-valuation', ['store' => $branch->id], $owner)->assertInertia(fn ($page) => $page->where('totals.cost_value', '3200.00'));

        // Split per store keeps each store's rows together, biggest first within the store:
        // A oils 4000, A grains 2940, then B oils 3200 (not A 4000, B 3200, A 2940).
        $this->asSystem(function (): void {
            $oils = Category::query()->create(['account_id' => $this->shop->account_id, 'name' => 'Oils']);
            $grains = Category::query()->create(['account_id' => $this->shop->account_id, 'name' => 'Grains']);
            $this->oil->update(['category_id' => $oils->id]);
            $this->rice->update(['category_id' => $grains->id]);
        });
        $this->report('stock-valuation', ['store' => 'all', 'by_store' => 1], $owner)->assertInertia(fn ($page) => $page
            ->where('rows.0.store', 'A Shop')->where('rows.0.category', 'Oils')
            ->where('rows.1.store', 'A Shop')->where('rows.1.category', 'Grains')
            ->where('rows.2.store', 'B Shop')->where('rows.2.cost_value', '3200.00')
            ->where('totals.cost_value', '10140.00'));

        // A manager asking for all stores, or another store, gets only their own.
        $this->report('sales-summary', ['store' => 'all'], $this->manager)->assertInertia(fn ($page) => $page->where('totals.net', '105.00')->where('filters.store', 'current')->has('stores', 0));
        $this->report('sales-summary', ['store' => $branch->id], $this->manager)->assertInertia(fn ($page) => $page->where('totals.net', '105.00'));
        $this->report('stock-valuation', ['store' => $branch->id], $this->manager)->assertInertia(fn ($page) => $page->where('totals.cost_value', '6940.00')); // rice 98 × 30 + oil 50 × 80
    }
}
