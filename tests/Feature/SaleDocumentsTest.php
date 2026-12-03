<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\PriceList;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleDocument;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsShop;
use Tests\Concerns\BuildsStores;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/** Phase 12C: office invoice, quotation, sales order, delivery challan. */
class SaleDocumentsTest extends TestCase
{
    use BuildsShop, BuildsStores, RefreshDatabase;

    private User $manager;

    private User $cashier;

    private Product $rice;

    private Product $oil;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-10 10:00:00');
        $this->makeShop();
        $this->manager = $this->shopUser();
        $this->cashier = $this->shopUser(User::ROLE_CASHIER);
        $this->rice = $this->stockedProduct(['name' => 'Rice', 'code' => 'RICE', 'selling_price' => '50', 'mrp' => '60', 'gst_rate' => '0'], '100', '40');
        $this->oil = $this->stockedProduct(['name' => 'Oil', 'code' => 'OIL', 'selling_price' => '210', 'mrp' => '220', 'gst_rate' => '5'], '100', '150');
        $this->customer = $this->shopCustomer(['credit_limit' => '0']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param array<string, mixed> $extra */
    private function makeDocument(string $kind, array $extra = [], ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->manager)->post(route('documents.store'), [
            'kind' => $kind,
            'customer_id' => $this->customer->id,
            'items' => [['product_id' => $this->rice->id, 'qty' => 10], ['product_id' => $this->oil->id, 'qty' => 2]],
            ...$extra,
        ]);
    }

    /** @param array<string, mixed> $extra */
    private function makeInvoice(array $extra = [], ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->manager)->post(route('invoices.store'), [
            'id' => (string) Str::uuid7(),
            'customer_id' => $this->customer->id,
            'items' => [['product_id' => $this->rice->id, 'qty' => 10], ['product_id' => $this->oil->id, 'qty' => 2]],
            'payments' => [],
            ...$extra,
        ]);
    }

    private function lastDocument(): SaleDocument
    {
        return $this->asSystem(fn () => SaleDocument::query()->with('items')->latest('created_at')->latest('id')->firstOrFail());
    }

    private function lastSale(): Sale
    {
        return $this->asSystem(fn () => Sale::query()->withoutGlobalScopes()->with('items')->latest('created_at')->latest('id')->firstOrFail());
    }

    private function fresh(SaleDocument $doc): SaleDocument
    {
        return $this->asSystem(fn () => SaleDocument::query()->findOrFail($doc->id));
    }

    public function test_quotation_to_order_to_challan_to_bill(): void
    {
        // Quotation: priced like a bill, numbered in its own series, no stock or dues.
        $this->makeDocument('quotation', ['valid_until' => '2026-11-25'])->assertSessionHasNoErrors();
        $quote = $this->lastDocument();
        $this->assertSame('SK10/2627/Q0001', $quote->number);
        $this->assertSame('920.00', (string) $quote->grand_total, '10 × 50 + 2 × 210');
        $this->assertSame('2026-11-25', $quote->valid_until?->toDateString());
        $this->assertSame('100.000', $this->stockQty($this->rice));

        // The form opens filled from the quotation.
        $this->actingAs($this->manager)->get(route('documents.create', ['kind' => 'order', 'from' => $quote->id]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('documents/Form')
                ->where('source.number', 'SK10/2627/Q0001')
                ->has('filled.items', 2)
                ->where('filled.items.0.qty', '10.000'));

        $this->makeDocument('order', ['from' => $quote->id])->assertSessionHasNoErrors();
        $order = $this->lastDocument();
        $this->assertSame('SK10/2627/O0001', $order->number);
        $this->assertSame(SaleDocument::DONE, $this->fresh($quote)->status);
        $this->assertSame($order->id, $this->fresh($quote)->next_document_id);
        $this->assertSame('100.000', $this->stockQty($this->rice), 'An order takes no stock');

        // A used quotation can't be used again.
        $this->makeDocument('order', ['from' => $quote->id])->assertSessionHasErrors('from');

        // The challan takes the goods out of stock at average cost.
        $this->makeDocument('challan', ['from' => $order->id])->assertSessionHasNoErrors();
        $challan = $this->lastDocument();
        $this->assertSame('SK10/2627/D0001', $challan->number);
        $this->assertSame('90.000', $this->stockQty($this->rice));
        $this->assertSame('98.000', $this->stockQty($this->oil));
        $this->assertSame('40.0000', (string) $challan->items->first()?->unit_cost);
        $this->assertSame('0.00', (string) $this->asSystem(fn () => $this->customer->refresh()->due_amount), 'A challan is not a bill');

        // The bill from the challan: same goods, no second stock out, cost from the challan.
        $this->makeInvoice(['from' => $challan->id, 'due_date' => '2026-11-25'])->assertSessionHasNoErrors();
        $sale = $this->lastSale();
        $this->assertSame('SK10/2627/0001', $sale->number, 'Office invoices use the store\'s 0 series');
        $this->assertSame(Sale::OFFICE, $sale->mode);
        $this->assertSame('0', $sale->counter_code);
        $this->assertNull($sale->device_id);
        $this->assertSame($challan->id, $sale->source_document_id);
        $this->assertSame('920.00', (string) $sale->grand_total);
        $this->assertSame('700.00', (string) $sale->cost_amount, '10 × 40 + 2 × 150');
        $this->assertSame('2026-11-25', $sale->due_date?->toDateString());
        $this->assertSame('90.000', $this->stockQty($this->rice));
        $this->assertSame('920.00', (string) $this->asSystem(fn () => $this->customer->refresh()->due_amount));
        $this->assertSame($sale->id, $this->fresh($challan)->sale_id);
        $this->assertSame(SaleDocument::DONE, $this->fresh($challan)->status);

        $this->actingAs($this->manager)->get(route('sales.show', $sale))->assertOk()
            ->assertInertia(fn ($page) => $page->where('sale.office', true)->where('sale.source_document.number', 'SK10/2627/D0001'));
        $this->actingAs($this->manager)->get(route('documents.print', $challan))->assertOk()->assertSee('DELIVERY CHALLAN');
        $this->actingAs($this->manager)->get(route('sales.print', $sale))->assertOk()->assertSee('Please pay by')->assertSee('Ref. SK10/2627/D0001');
    }

    public function test_an_office_invoice_can_be_left_unpaid_with_a_due_date(): void
    {
        // Part paid now, the rest on the customer's account.
        $this->makeInvoice([
            'due_date' => '2026-11-30',
            'payments' => [['payment_method_id' => $this->methodId('cash'), 'amount' => '200']],
        ])->assertSessionHasNoErrors();
        $sale = $this->lastSale();
        $this->assertSame('200.00', (string) $sale->paid_amount);
        $this->assertSame('720.00', $sale->balance_due);
        $this->assertSame('720.00', (string) $this->asSystem(fn () => $this->customer->refresh()->due_amount));
        $this->assertSame('90.000', $this->stockQty($this->rice), 'Stock goes out with the invoice');

        // Fully paid: no due date is kept.
        $this->makeInvoice(['due_date' => '2026-11-30', 'payments' => [['payment_method_id' => $this->methodId('cash'), 'amount' => '920']]])->assertSessionHasNoErrors();
        $this->assertNull($this->lastSale()->due_date);

        // More than the invoice is refused (no change at a desk).
        $this->makeInvoice(['payments' => [['payment_method_id' => $this->methodId('cash'), 'amount' => '1000']]])->assertSessionHasErrors('payments');
        // Unpaid needs a customer from the list.
        $this->makeInvoice(['customer_id' => null, 'customer_name' => 'Walk-in Ravi'])->assertSessionHasErrors('customer_id');
        // A due date in the past is refused.
        $this->makeInvoice(['due_date' => '2026-11-01'])->assertSessionHasErrors('due_date');

        // Office invoices sit in the GST documents list as their own series.
        $this->actingAs($this->manager)->get(route('gst.gstr1', ['period' => '2026-11']))->assertOk();
    }

    public function test_a_bill_from_a_challan_keeps_its_goods_and_customer(): void
    {
        $this->makeDocument('challan')->assertSessionHasNoErrors();
        $challan = $this->lastDocument();
        $this->actingAs($this->manager)->get(route('invoices.create', ['from' => $challan->id]))->assertOk()
            ->assertInertia(fn ($page) => $page->where('lockedLines', true));

        $this->makeInvoice(['from' => $challan->id, 'items' => [['product_id' => $this->rice->id, 'qty' => 9], ['product_id' => $this->oil->id, 'qty' => 2]]])
            ->assertSessionHasErrors('items');
        $other = $this->shopCustomer(['name' => 'Ravi Traders', 'phone' => '9000000001']);
        $this->makeInvoice(['from' => $challan->id, 'customer_id' => $other->id])->assertSessionHasErrors('customer_id');

        // Rates may change.
        $this->makeInvoice(['from' => $challan->id, 'items' => [['product_id' => $this->rice->id, 'qty' => 10, 'rate' => '48'], ['product_id' => $this->oil->id, 'qty' => 2]]])
            ->assertSessionHasNoErrors();
        $this->assertSame('900.00', (string) $this->lastSale()->grand_total);
        $this->assertSame('90.000', $this->stockQty($this->rice));
    }

    public function test_cancelling_opens_the_earlier_document_again(): void
    {
        $this->makeDocument('order')->assertSessionHasNoErrors();
        $order = $this->lastDocument();
        $this->makeDocument('challan', ['from' => $order->id])->assertSessionHasNoErrors();
        $challan = $this->lastDocument();
        $this->makeInvoice(['from' => $challan->id])->assertSessionHasNoErrors();
        $sale = $this->lastSale();

        // Something was made from the challan: it can't be cancelled until the bill is.
        $this->actingAs($this->manager)->post(route('documents.cancel', $challan))->assertSessionHasErrors('document');

        // Cancelling the bill: the challan is open again and the goods are still out.
        $this->actingAs($this->manager)->post(route('sales.cancel', $sale))->assertSessionHasNoErrors();
        $this->assertSame(SaleDocument::OPEN, $this->fresh($challan)->status);
        $this->assertNull($this->fresh($challan)->sale_id);
        $this->assertSame('90.000', $this->stockQty($this->rice));
        $this->assertSame('0.00', (string) $this->asSystem(fn () => $this->customer->refresh()->due_amount));

        // Cancelling the challan: goods come back, the order is open again.
        $this->actingAs($this->manager)->post(route('documents.cancel', $challan), ['reason' => 'Returned unopened'])->assertSessionHasNoErrors();
        $this->assertSame(SaleDocument::CANCELLED, $this->fresh($challan)->status);
        $this->assertSame('100.000', $this->stockQty($this->rice));
        $this->assertSame('100.000', $this->stockQty($this->oil));
        $this->assertSame(SaleDocument::OPEN, $this->fresh($order)->status);
        $this->assertNull($this->fresh($order)->next_document_id);

        $this->actingAs($this->manager)->post(route('documents.cancel', $challan))->assertSessionHasErrors('document');
    }

    public function test_an_open_quotation_can_be_changed_but_not_a_challan(): void
    {
        $this->makeDocument('quotation')->assertSessionHasNoErrors();
        $quote = $this->lastDocument();

        $this->actingAs($this->manager)->put(route('documents.update', $quote), [
            'customer_id' => $this->customer->id,
            'items' => [['product_id' => $this->oil->id, 'qty' => 5, 'rate' => '200']],
            'notes' => 'Delivery in 3 days',
        ])->assertSessionHasNoErrors();
        $changed = $this->lastDocument();
        $this->assertSame($quote->number, $changed->number);
        $this->assertCount(1, $changed->items);
        $this->assertSame('1000.00', (string) $changed->grand_total);
        $this->assertSame('Delivery in 3 days', $changed->notes);

        $this->makeDocument('challan')->assertSessionHasNoErrors();
        $challan = $this->lastDocument();
        $this->actingAs($this->manager)->put(route('documents.update', $challan), [
            'customer_id' => $this->customer->id, 'items' => [['product_id' => $this->oil->id, 'qty' => 1]],
        ])->assertSessionHasErrors('document');
        $this->actingAs($this->manager)->get(route('documents.edit', $challan))->assertRedirect(route('documents.show', $challan));

        // The database itself refuses to delete a challan's lines or any document.
        $this->inShop($this->shop, function () use ($challan) {
            $this->assertSame(0, DB::transaction(fn () => DB::table('sale_document_items')->where('sale_document_id', $challan->id)->delete()));
            $this->expectException(QueryException::class);
            DB::transaction(fn () => DB::table('sale_documents')->where('id', $challan->id)->delete());
        });
    }

    public function test_a_prospect_can_be_quoted_by_name_at_their_list_rate(): void
    {
        $this->actingAs($this->manager)->post(route('documents.store'), [
            'kind' => 'quotation', 'customer_name' => 'New Hotel', 'customer_phone' => '9123456780',
            'items' => [['product_id' => $this->rice->id, 'qty' => 1]],
        ])->assertSessionHasNoErrors();
        $this->assertSame('New Hotel', $this->lastDocument()->customer_name);
        $this->actingAs($this->manager)->post(route('documents.store'), [
            'kind' => 'quotation', 'items' => [['product_id' => $this->rice->id, 'qty' => 1]],
        ])->assertSessionHasErrors('customer_id');

        $list = $this->asSystem(fn () => PriceList::query()->create(['account_id' => $this->shop->account_id, 'name' => 'Wholesale', 'discount_pct' => '10']));
        $this->asSystem(fn () => $this->customer->forceFill(['price_list_id' => $list->id])->save());
        $this->makeDocument('quotation')->assertSessionHasNoErrors();
        $quote = $this->lastDocument();
        $this->assertSame('Wholesale', $quote->price_list_name);
        $this->assertSame('45.00', (string) $quote->items->first()?->rate);
    }

    public function test_cashiers_and_other_stores_cannot_reach_documents(): void
    {
        $this->makeDocument('quotation')->assertSessionHasNoErrors();
        $quote = $this->lastDocument();

        $this->actingAs($this->cashier)->get(route('documents.index'))->assertForbidden();
        $this->makeInvoice(user: $this->cashier)->assertForbidden();

        $other = $this->storeWithLicence(['state_code' => '33']);
        $theirManager = $this->staffMember($other, User::ROLE_MANAGER);
        $this->actingAs($theirManager)->get(route('documents.show', $quote))->assertNotFound();
        $this->inShop($other, fn () => $this->assertSame(0, DB::table('sale_documents')->count() + DB::table('sale_document_items')->count()));

        $this->expectException(QueryException::class);
        $this->inShop($other, fn () => DB::table('sale_documents')->insert([
            'id' => (string) Str::uuid7(), 'account_id' => $this->shop->account_id, 'store_id' => $this->shop->id, 'kind' => 'quotation',
            'number' => 'X', 'doc_date' => '2026-11-10', 'created_at' => now(), 'updated_at' => now(),
        ]));
    }
}
