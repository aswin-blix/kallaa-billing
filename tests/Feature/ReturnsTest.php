<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureDeviceKey;
use App\Models\Customer;
use App\Models\Einvoice;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Cash\DayCash;
use App\Support\Gst\GstPeriod;
use App\Support\Gst\Gstr1Builder;
use App\Support\Gst\GstScope;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsShop;
use Tests\Concerns\BuildsStores;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/** Phase 12D: sale returns (part of a bill) and purchase returns. */
class ReturnsTest extends TestCase
{
    use BuildsShop, BuildsStores, RefreshDatabase;

    private string $deviceKey = '0190f3a2-0000-7000-8000-00000000d12d';

    private User $manager;

    private User $cashier;

    private Product $rice;

    private Product $oil;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-10 10:00:00');
        config(['einvoice.provider' => 'practice']);
        $this->makeShop();
        $this->counter($this->shop, key: $this->deviceKey, code: 'A');
        $this->manager = $this->shopUser();
        $this->cashier = $this->shopUser(User::ROLE_CASHIER);
        $this->rice = $this->stockedProduct(['name' => 'Rice', 'selling_price' => '50', 'gst_rate' => '0', 'price_includes_tax' => true, 'hsn' => '100630'], '100', '40');
        $this->oil = $this->stockedProduct(['name' => 'Oil', 'selling_price' => '210', 'gst_rate' => '5', 'price_includes_tax' => true, 'hsn' => '151219'], '100', '150');
        $this->customer = $this->shopCustomer(['credit_limit' => '0']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @param  list<array{0: Product, 1: int|string}>  $items
     * @param  array<string, mixed>  $extra
     */
    private function sell(array $items, string $paid, array $extra = []): Sale
    {
        $id = (string) Str::uuid7();
        $this->actingAs($this->manager)->withCookie(EnsureDeviceKey::COOKIE, $this->deviceKey)->post(route('billing.store'), [
            'id' => $id,
            'mode' => 'quick',
            'items' => array_map(fn ($i) => ['product_id' => $i[0]->id, 'qty' => $i[1]], $items),
            'payments' => bccomp($paid, '0', 2) > 0 ? [['payment_method_id' => $this->methodId('cash'), 'amount' => $paid]] : [],
            ...$extra,
        ])->assertSessionHasNoErrors();

        return $this->sale($id);
    }

    private function sale(string $id): Sale
    {
        return $this->asSystem(fn () => Sale::query()->withoutGlobalScopes()->with('items')->findOrFail($id));
    }

    /**
     * @param  array<int, int|string>  $qty  quantity per bill line (by position)
     * @param  array<string, mixed>  $extra
     */
    private function giveBack(Sale $sale, array $qty, array $extra = [], ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->manager)->post(route('sales.return.store', $sale->id), [
            'items' => $sale->items->values()->map(fn ($item, $i) => ['sale_item_id' => $item->id, 'qty' => $qty[$i] ?? 0, 'restock' => true])->all(),
            ...$extra,
        ]);
    }

    private function lastReturn(): SaleReturn
    {
        return $this->asSystem(fn () => SaleReturn::query()->withoutGlobalScopes()->with('items')->latest('created_at')->latest('id')->firstOrFail());
    }

    /** @return array<string, mixed> */
    private function dayCash(): array
    {
        return $this->inShop($this->shop, fn () => app(DayCash::class)->figures(now()->toDateString()));
    }

    public function test_part_of_a_paid_bill_comes_back_and_the_money_is_paid_back(): void
    {
        // Rice 2 × 50 + oil 3 × 210 (tax included at 5%: 600 + 30).
        $sale = $this->sell([[$this->rice, 2], [$this->oil, 3]], '730');

        $this->actingAs($this->manager)->get(route('sales.return', $sale->id))->assertOk()
            ->assertInertia(fn ($page) => $page->component('sales/Return')->has('lines', 2)->where('lines.1.qty', '3.000'));

        // Money to pay back needs a payment method.
        $this->giveBack($sale, [0, 1])->assertSessionHasErrors('refund_method_id');
        $this->giveBack($sale, [0, 1], ['refund_method_id' => $this->methodId('cash'), 'reason' => 'Leaking'])->assertSessionHasNoErrors();

        $return = $this->lastReturn();
        $this->assertSame('SK10/2627/C0001', $return->number, 'Returns use the credit note series');
        $this->assertSame(['210.00', '200.00', '5.00', '5.00', '0.00', '210.00', 'cash'], [
            (string) $return->grand_total, (string) $return->taxable_amount, (string) $return->cgst_amount, (string) $return->sgst_amount,
            (string) $return->due_reduced, (string) $return->refund_amount, $return->refund_kind,
        ]);
        $this->assertSame('150.00', (string) $return->cost_amount, 'Back on the shelf at the cost it was sold at');
        $this->assertSame('98.000', $this->stockQty($this->oil));

        $sale = $this->sale($sale->id);
        $this->assertSame(['210.00', '520.00', '0.00'], [(string) $sale->returned_amount, (string) $sale->paid_amount, $sale->balance_due]);

        // The drawer: 730 taken, 210 paid back.
        $cash = $this->dayCash();
        $this->assertSame(['730.00', '210.00'], [$cash['cash_sales'], $cash['cash_refunds']]);
        $this->assertSame(['returns' => 1, 'returns_total' => '210.00'], array_intersect_key($cash['summary'], ['returns' => 0, 'returns_total' => 0]));

        // Reports take the return off.
        $report = fn (string $key) => $this->actingAs($this->manager)->get(route('reports.show', ['report' => $key]));
        $report('item-sales')->assertInertia(fn ($page) => $page->where('rows.0.name', 'Oil')->where('rows.0.qty', '2.000')->where('rows.0.sales', '420.00'));
        $report('sales-summary')->assertInertia(fn ($page) => $page->where('rows.0.net', '730.00')->where('rows.0.returns', '210.00')->where('rows.0.net_after_returns', '520.00'));
        // Profit: (100 + 600 − 200) before GST, cost (80 + 450 − 150).
        $report('profit')->assertInertia(fn ($page) => $page->where('rows.0.sales', '500.00')->where('rows.0.cost', '380.00'));

        // The bill can no longer be cancelled as a whole; the rest can come back.
        $this->actingAs($this->manager)->withCookie(EnsureDeviceKey::COOKIE, $this->deviceKey)
            ->post(route('sales.cancel', $sale->id))->assertSessionHasErrors('sale');
        $this->giveBack($sale, [3, 0])->assertSessionHasErrors('items.0.qty');
        $this->giveBack($sale, [2, 2], ['refund_method_id' => $this->methodId('cash')])->assertSessionHasNoErrors();

        $last = $this->lastReturn();
        $this->assertSame(['SK10/2627/C0002', '520.00'], [$last->number, (string) $last->grand_total], 'The last return takes what is left of the bill');
        $sale = $this->sale($sale->id);
        $this->assertSame(['730.00', '0.00'], [(string) $sale->returned_amount, (string) $sale->paid_amount]);
        $this->assertSame('100.000', $this->stockQty($this->rice));
        $this->assertSame('100.000', $this->stockQty($this->oil));

        $this->actingAs($this->manager)->get(route('sales.return', $sale->id))->assertRedirect(route('sales.show', $sale->id));
        $this->actingAs($this->manager)->get(route('sale-returns.print', $last->id))->assertOk()->assertSee('CREDIT NOTE')->assertSee('SK1A/2627/0001');
    }

    public function test_a_return_on_a_credit_bill_first_comes_off_what_is_owed(): void
    {
        $sale = $this->sell([[$this->oil, 2]], '100', ['customer_id' => $this->customer->id]);
        $this->assertSame('320.00', (string) $this->asSystem(fn () => $this->customer->refresh()->due_amount));

        // One oil back, damaged: off the 320 still owed, nothing paid back, not back on the shelf.
        $this->actingAs($this->manager)->post(route('sales.return.store', $sale->id), [
            'items' => [['sale_item_id' => $sale->items->first()?->id, 'qty' => 1, 'restock' => false]],
        ])->assertSessionHasNoErrors();
        $return = $this->lastReturn();
        $this->assertSame(['210.00', '210.00', '0.00', '0.00'], [(string) $return->grand_total, (string) $return->due_reduced, (string) $return->refund_amount, (string) $return->cost_amount]);
        $this->assertSame('98.000', $this->stockQty($this->oil));
        $this->assertSame('110.00', $this->sale($sale->id)->balance_due);
        $this->assertSame('110.00', (string) $this->asSystem(fn () => $this->customer->refresh()->due_amount));

        // The second: 110 off what is owed, 100 paid back.
        $this->giveBack($this->sale($sale->id), [1], ['refund_method_id' => $this->methodId('upi'), 'refund_reference' => 'UPI123'])->assertSessionHasNoErrors();
        $return = $this->lastReturn();
        $this->assertSame(['110.00', '100.00', 'upi', 'UPI123'], [(string) $return->due_reduced, (string) $return->refund_amount, $return->refund_kind, $return->refund_reference]);
        $this->assertSame('0.00', (string) $this->asSystem(fn () => $this->customer->refresh()->due_amount));
        $this->assertSame('0.00', $this->dayCash()['cash_refunds'], 'Paid back by UPI, not from the drawer');
    }

    public function test_a_receipt_cannot_be_cancelled_once_money_was_paid_back_on_its_bill(): void
    {
        $sale = $this->sell([[$this->oil, 2]], '0', ['customer_id' => $this->customer->id]);
        $this->actingAs($this->manager)->post(route('receipts.store'), [
            'customer_id' => $this->customer->id, 'payment_method_id' => $this->methodId('cash'), 'amount' => 420, 'received_on' => now()->toDateString(),
        ])->assertSessionHasNoErrors();
        $receipt = $this->asSystem(fn () => DB::table('receipts')->where('customer_id', $this->customer->id)->value('id'));

        $this->giveBack($this->sale($sale->id), [1], ['refund_method_id' => $this->methodId('cash')])->assertSessionHasNoErrors();
        $this->actingAs($this->manager)->post(route('receipts.cancel', $receipt))->assertSessionHasErrors('receipt');
        $this->assertSame('210.00', (string) $this->sale($sale->id)->paid_amount);
    }

    public function test_gst_return_counts_returns_in_the_credit_note_series(): void
    {
        $hotel = $this->shopCustomer(['name' => 'Hotel Saravana', 'gstin' => '33AAGCB7383J1ZF', 'state_code' => '33']);
        Carbon::setTestNow('2026-10-20 10:00:00');
        $walkIn = $this->sell([[$this->oil, 1]], '210');
        $b2b = $this->sell([[$this->oil, 2]], '420', ['customer_id' => $hotel->id]);

        // November: one bill cancelled whole (credit note C0001), one oil of the other returned (C0002).
        Carbon::setTestNow('2026-11-05 10:00:00');
        $this->actingAs($this->manager)->withCookie(EnsureDeviceKey::COOKIE, $this->deviceKey)
            ->post(route('sales.cancel', $walkIn->id))->assertSessionHasNoErrors();
        $this->giveBack($b2b, [1], ['refund_method_id' => $this->methodId('cash')])->assertSessionHasNoErrors();

        $g1 = $this->inShop($this->shop, function () {
            $scope = GstScope::current(app(TenantContext::class));

            return app(Gstr1Builder::class)->build($scope, GstPeriod::for($scope->store, '2026-11'));
        });
        $this->assertSame([['nature' => 'credit_note', 'series' => 'SK10/2627', 'from' => 'SK10/2627/C0001', 'to' => 'SK10/2627/C0002', 'total' => 2, 'cancelled' => 0, 'net' => 2]], $g1['docs']);
        $this->assertCount(1, $g1['cdnr']);
        $this->assertSame(['SK10/2627/C0002', $b2b->number, '210.00'], [$g1['cdnr'][0]['number'], $g1['cdnr'][0]['bill_number'], $g1['cdnr'][0]['value']]);
        $this->assertSame([['rate' => '5.00', 'taxable' => '200.00', 'igst' => '0.00', 'cgst' => '5.00', 'sgst' => '5.00']], $g1['cdnr'][0]['rates']);
        // B2C: the walk-in bill's credit note takes off 200 taxable.
        $this->assertSame('-200.00', $g1['b2cs'][0]['taxable']);
        $this->assertSame('-400.00', $g1['totals']['taxable']);
        $this->assertSame(2, $g1['totals']['credit_notes']);
    }

    public function test_a_return_on_an_e_invoiced_bill_gets_its_own_credit_note_e_invoice(): void
    {
        $this->asSystem(fn () => Store::query()->withoutGlobalScopes()->whereKey($this->shop->id)->update([
            'gstin' => '33AAPFU0939F1Z2', 'address' => '12 Car Street', 'city' => 'Chennai', 'pincode' => '600001',
            'gst_turnover_above_5cr' => true, 'einvoice_enabled' => true,
        ]));
        $hotel = $this->shopCustomer(['name' => 'Hotel Saravana', 'gstin' => '33AAGCB7383J1ZF', 'state_code' => '33', 'address' => '4 Mount Road', 'city' => 'Chennai', 'pincode' => '600002']);
        $sale = $this->sell([[$this->oil, 2], [$this->rice, 4]], '620', ['customer_id' => $hotel->id]);

        $this->giveBack($sale, [1, 0], ['refund_method_id' => $this->methodId('cash')])->assertSessionHasNoErrors();
        $return = $this->lastReturn();

        $rows = $this->asSystem(fn () => Einvoice::query()->withoutGlobalScopes()->where('sale_id', $sale->id)->orderBy('created_at')->get());
        $this->assertSame([[Einvoice::INVOICE, Einvoice::GENERATED, null], [Einvoice::CREDIT_NOTE, Einvoice::GENERATED, $return->id]], $rows->map(fn (Einvoice $e) => [$e->doc_type, $e->status, $e->sale_return_id])->all());
        $this->assertSame($return->number, $rows[1]->doc_number);
        $this->actingAs($this->manager)->get(route('sale-returns.print', $return->id))->assertOk()->assertSee((string) $rows[1]->irn);
    }

    public function test_goods_go_back_to_the_supplier(): void
    {
        $supplier = $this->asSystem(fn () => Supplier::query()->create(['account_id' => $this->shop->account_id, 'code' => '', 'name' => 'Balaji', 'gstin' => '33AAGCB7383J1ZF', 'state_code' => '33', 'is_active' => true]));
        // 10 bags at 30 + 5% GST (315), 2 bags free; 100 paid now.
        $this->actingAs($this->manager)->post(route('purchases.store'), [
            'supplier_id' => $supplier->id, 'purchase_date' => now()->toDateString(), 'prices_include_tax' => false, 'post_now' => true,
            'paid_now' => 100, 'payment_method_id' => $this->methodId('cash'),
            'items' => [['product_id' => $this->rice->id, 'qty' => 10, 'free_qty' => 2, 'rate' => 30, 'gst_rate' => '5']],
        ])->assertSessionHasNoErrors();
        $purchase = $this->asSystem(fn () => Purchase::query()->withoutGlobalScopes()->with('items')->latest('created_at')->firstOrFail());
        $item = $purchase->items->firstOrFail();
        $this->assertSame('112.000', $this->stockQty($this->rice));

        $back = fn (int|string $qty, array $extra = []) => $this->actingAs($this->manager)->post(route('purchases.return.store', $purchase->id), [
            'items' => [['purchase_item_id' => $item->id, 'qty' => $qty]], ...$extra,
        ]);

        // Four bags back: their share 126, off the 215 still owed.
        $back(4)->assertSessionHasNoErrors();
        $first = $this->asSystem(fn () => DB::table('purchase_returns')->where('purchase_id', $purchase->id)->orderBy('number')->first());
        $this->assertSame(['SK10/2627/P0001', '126.00', '126.00', '0.00', '120.00'], [$first->number, $first->grand_total, $first->due_reduced, $first->refund_amount, $first->taxable_amount]);
        $this->assertSame('108.000', $this->stockQty($this->rice));
        $this->assertSame('89.00', $this->asSystem(fn () => $purchase->refresh()->balance_due));

        // Can't send back more than came in; the rest (6 paid + 2 free) takes what is left of the line.
        $back(9)->assertSessionHasErrors('items.0.qty');
        $back(8)->assertSessionHasErrors('refund_method_id');
        $back(8, ['refund_method_id' => $this->methodId('cash')])->assertSessionHasNoErrors();
        $second = $this->asSystem(fn () => DB::table('purchase_returns')->where('purchase_id', $purchase->id)->orderByDesc('number')->first());
        $this->assertSame(['SK10/2627/P0002', '189.00', '89.00', '100.00'], [$second->number, $second->grand_total, $second->due_reduced, $second->refund_amount]);
        $purchase = $this->asSystem(fn () => $purchase->refresh());
        $this->assertSame(['315.00', '0.00', '0.00'], [(string) $purchase->returned_amount, (string) $purchase->paid_amount, $purchase->balance_due]);
        $this->assertSame('100.000', $this->stockQty($this->rice));

        // Cash: 100 paid out, 100 back.
        $this->assertSame('0.00', $this->dayCash()['cash_supplier_payments']);
        $this->actingAs($this->manager)->post(route('purchases.cancel', $purchase->id))->assertSessionHasErrors('purchase');
        $this->actingAs($this->manager)->get(route('purchase-returns.print', $second->id))->assertOk()->assertSee('DEBIT NOTE');
        $this->actingAs($this->manager)->get(route('reports.show', ['report' => 'supplier-dues']))->assertInertia(fn ($page) => $page->has('rows', 0));
    }

    public function test_returns_are_kept_to_their_store_and_never_deleted(): void
    {
        $sale = $this->sell([[$this->oil, 1]], '210');
        $this->giveBack($sale, [1], user: $this->cashier)->assertForbidden();
        $this->actingAs($this->cashier)->get(route('sales.return', $sale->id))->assertForbidden();
        $this->giveBack($sale, [1], ['refund_method_id' => $this->methodId('cash')])->assertSessionHasNoErrors();
        $return = $this->lastReturn();

        $other = $this->storeWithLicence(['state_code' => '33']);
        $theirManager = $this->staffMember($other, User::ROLE_MANAGER);
        $this->actingAs($theirManager)->get(route('sales.return', $sale->id))->assertNotFound();
        $this->actingAs($theirManager)->get(route('sale-returns.print', $return->id))->assertNotFound();
        $this->inShop($other, fn () => $this->assertSame(0, DB::table('sale_returns')->count() + DB::table('sale_return_items')->count()
            + DB::table('purchase_returns')->count() + DB::table('purchase_return_items')->count()));

        // The app can't delete a credit note, even in its own store.
        try {
            $this->inShop($this->shop, fn () => DB::table('sale_returns')->where('id', $return->id)->delete());
            $this->fail('A credit note was deleted.');
        } catch (QueryException) {
            // permission denied
        }

        $this->expectException(QueryException::class);
        $this->inShop($other, fn () => DB::table('sale_returns')->insert([
            'id' => (string) Str::uuid7(), 'account_id' => $this->shop->account_id, 'store_id' => $this->shop->id, 'sale_id' => $sale->id,
            'number' => 'X', 'return_date' => '2026-11-10', 'created_at' => now(), 'updated_at' => now(),
        ]));
    }
}
